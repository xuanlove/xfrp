// Copyright 2017 fatedier, fatedier@gmail.com
//
// Licensed under the Apache License, Version 2.0 (the "License");
// you may not use this file except in compliance with the License.
// You may obtain a copy of the License at
//
//     http://www.apache.org/licenses/LICENSE-2.0
//
// Unless required by applicable law or agreed to in writing, software
// distributed under the License is distributed on an "AS IS" BASIS,
// WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
// See the License for the specific language governing permissions and
// limitations under the License.

package net

import (
	"compress/gzip"
	"io"
	"net/http"
	"strings"
	"sync"
	"time"

	"github.com/fatedier/frp/pkg/util/util"
)

type HTTPAuthMiddleware struct {
	user   string
	passwd string
	token  string
	// previousToken holds the token from before the most recent
	// UpdateToken call. The Middleware accepts it as a grace-period
	// credential so that dashboard links and cookies carrying the old
	// token remain valid for a bounded grace period.
	previousToken       string
	previousTokenExpiry time.Time
	tokenMu             sync.RWMutex
	authFailDelay       time.Duration
}

func NewHTTPAuthMiddleware(user, passwd string) *HTTPAuthMiddleware {
	return &HTTPAuthMiddleware{
		user:   user,
		passwd: passwd,
	}
}

func (authMid *HTTPAuthMiddleware) SetAuthFailDelay(delay time.Duration) *HTTPAuthMiddleware {
	authMid.authFailDelay = delay
	return authMid
}

// SetToken enables a query-parameter token bypass. When a non-empty token is
// set, requests carrying a matching "?token=" query parameter are served
// without HTTP Basic Auth.
func (authMid *HTTPAuthMiddleware) SetToken(token string) *HTTPAuthMiddleware {
	authMid.tokenMu.Lock()
	defer authMid.tokenMu.Unlock()
	authMid.token = token
	return authMid
}

// UpdateToken atomically replaces the dashboard token at runtime without
// restarting the server. Safe for concurrent use with Middleware requests.
// This enables remote token distribution (e.g. via heartbeat responses)
// where the token lives only in memory and is never written to the config
// file.
//
// The previous token is retained for a five-minute grace period.
func (authMid *HTTPAuthMiddleware) UpdateToken(token string) {
	authMid.tokenMu.Lock()
	defer authMid.tokenMu.Unlock()
	if authMid.token != token {
		authMid.previousToken = authMid.token
		authMid.previousTokenExpiry = time.Now().Add(5 * time.Minute)
	}
	authMid.token = token
	if token == "" {
		authMid.previousToken = ""
		authMid.previousTokenExpiry = time.Time{}
	}
}

// GetToken returns the current token under a read lock. Safe for concurrent
// use from HTTP request handlers and cross-package callers.
func (authMid *HTTPAuthMiddleware) GetToken() string {
	authMid.tokenMu.RLock()
	defer authMid.tokenMu.RUnlock()
	return authMid.token
}

// matchToken accepts the previous token only for a bounded grace period.
func (authMid *HTTPAuthMiddleware) matchToken(candidate string) string {
	if candidate == "" {
		return ""
	}
	authMid.tokenMu.RLock()
	defer authMid.tokenMu.RUnlock()
	if util.ConstantTimeEqString(candidate, authMid.token) {
		return authMid.token
	}
	if time.Now().Before(authMid.previousTokenExpiry) && util.ConstantTimeEqString(candidate, authMid.previousToken) {
		return authMid.previousToken
	}
	return ""
}

// setDashboardCookie writes the frp_dashboard_token HttpOnly cookie used to
// keep subsequent static-asset requests authenticated without re-sending
// ?token= on every URL.
func setDashboardCookie(w http.ResponseWriter, r *http.Request, token string) {
	http.SetCookie(w, &http.Cookie{
		Name:     "frp_dashboard_token",
		Value:    token,
		Path:     "/",
		HttpOnly: true,
		Secure:   r.TLS != nil,
		SameSite: http.SameSiteLaxMode,
		MaxAge:   86400 * 7,
	})
}

func (authMid *HTTPAuthMiddleware) Middleware(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		// Token bypass (query parameter or cookie):
		// Allows sharing dashboard links without exposing Basic Auth credentials.
		// Disabled when no token is configured.
		//
		// Security scoping:
		//   - Non-API paths (dashboard pages, static assets): token bypass always
		//     applies — visitors can view the dashboard UI without Basic Auth.
		//   - API paths (/api/...): token bypass ONLY applies to GET requests
		//     (read-only data fetches the dashboard needs to render). Write
		//     operations (POST/PUT/DELETE) always require Basic Auth, so a
		//     leaked token cannot be used to modify proxies or server config.
		path := r.URL.Path
		basicOnly := strings.HasPrefix(path, "/api/v2/admin/") || path == "/api/reload" ||
			strings.HasPrefix(path, "/debug/")
		if r.Method == http.MethodGet && !basicOnly {
			if token := authMid.matchToken(r.URL.Query().Get("token")); token != "" {
				setDashboardCookie(w, r, token)
				next.ServeHTTP(w, r)
				return
			}
			if cookie, err := r.Cookie("frp_dashboard_token"); err == nil && authMid.matchToken(cookie.Value) != "" {
				next.ServeHTTP(w, r)
				return
			}
		}

		// Empty credentials mean the administrator has not configured
		// authentication. Reject all requests rather than silently
		// allowing them through (fail-closed).
		if authMid.user == "" && authMid.passwd == "" {
			if authMid.authFailDelay > 0 {
				time.Sleep(authMid.authFailDelay)
			}
			w.Header().Set("WWW-Authenticate", `Basic realm="Restricted"`)
			http.Error(w, http.StatusText(http.StatusUnauthorized), http.StatusUnauthorized)
			return
		}

		reqUser, reqPasswd, hasAuth := r.BasicAuth()
		if hasAuth && util.ConstantTimeEqString(reqUser, authMid.user) &&
			util.ConstantTimeEqString(reqPasswd, authMid.passwd) {
			next.ServeHTTP(w, r)
		} else {
			if authMid.authFailDelay > 0 {
				time.Sleep(authMid.authFailDelay)
			}
			w.Header().Set("WWW-Authenticate", `Basic realm="Restricted"`)
			http.Error(w, http.StatusText(http.StatusUnauthorized), http.StatusUnauthorized)
		}
	})
}

type HTTPGzipWrapper struct {
	h http.Handler
}

func (gw *HTTPGzipWrapper) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if !strings.Contains(r.Header.Get("Accept-Encoding"), "gzip") {
		gw.h.ServeHTTP(w, r)
		return
	}
	w.Header().Set("Content-Encoding", "gzip")
	gz := gzip.NewWriter(w)
	defer gz.Close()
	gzr := gzipResponseWriter{Writer: gz, ResponseWriter: w}
	gw.h.ServeHTTP(gzr, r)
}

func MakeHTTPGzipHandler(h http.Handler) http.Handler {
	return &HTTPGzipWrapper{
		h: h,
	}
}

type gzipResponseWriter struct {
	io.Writer
	http.ResponseWriter
}

func (w gzipResponseWriter) Write(b []byte) (int, error) {
	return w.Writer.Write(b)
}
