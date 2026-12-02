// Copyright 2026 The frp Authors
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

package http

import (
	"bytes"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"io"
	"net/http"
	"strconv"
	"sync"
	"time"

	"github.com/gorilla/mux"
)

// SignedBodyKey is the context key used to store the verified request body
// so that downstream handlers can read it without re-reading the original
// (already consumed) request body.
const SignedBodyKey = "__xfrp_signed_body__"

// maxBodyBytes bounds the request body read by the signature middleware to
// limit memory use and mitigate denial-of-service via oversized payloads.
const maxBodyBytes = 10 << 20

// maxNonceLen bounds the X-Nonce header value; it is an attacker-controlled
// string used as a map key, so its length must be capped.
const maxNonceLen = 64

// nonceRegistry records recently used nonces to reject replays. Entries live
// for ttl seconds (covering the timestamp acceptance window) and the map is
// bounded: when it grows past maxEntries, expired entries are swept.
type nonceRegistry struct {
	mu         sync.Mutex
	seen       map[string]int64 // nonce -> expiry unix seconds
	ttl        int64
	maxEntries int
}

func newNonceRegistry(ttl int64) *nonceRegistry {
	if ttl < 60 {
		ttl = 60
	}
	return &nonceRegistry{
		seen:       make(map[string]int64),
		ttl:        ttl,
		maxEntries: 4096,
	}
}

// checkAndStore returns true if the nonce has not been seen before (and
// records it), false if it is a replay.
func (r *nonceRegistry) checkAndStore(nonce string) bool {
	now := time.Now().Unix()
	r.mu.Lock()
	defer r.mu.Unlock()

	if r.seen[nonce] > now {
		return false
	}
	// Bound memory: sweep expired entries once the map grows large.
	if len(r.seen) >= r.maxEntries {
		for k, exp := range r.seen {
			if exp <= now {
				delete(r.seen, k)
			}
		}
		if len(r.seen) >= r.maxEntries {
			return false
		}
	}
	r.seen[nonce] = now + r.ttl
	return true
}

// SignAuthMiddleware verifies an HMAC over the request target and body digest.
// Each signed request must include a fresh nonce within the timestamp window.
func SignAuthMiddleware(adminSecret string, maxSkewSeconds int64) mux.MiddlewareFunc {
	if maxSkewSeconds <= 0 || maxSkewSeconds > 3600 {
		maxSkewSeconds = 300
	}
	nonces := newNonceRegistry(2 * maxSkewSeconds)

	return func(next http.Handler) http.Handler {
		return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			if adminSecret == "" {
				writeSignAuthError(w, http.StatusUnauthorized, "admin API not configured")
				return
			}

			token := r.Header.Get("X-Admin-Token")
			if token == "" || !hmac.Equal([]byte(token), []byte(adminSecret)) {
				writeSignAuthError(w, http.StatusUnauthorized, "invalid admin token")
				return
			}

			sig := r.Header.Get("X-Signature")
			tsStr := r.Header.Get("X-Timestamp")
			if sig == "" || tsStr == "" {
				writeSignAuthError(w, http.StatusUnauthorized, "missing signature headers")
				return
			}

			ts, err := strconv.ParseInt(tsStr, 10, 64)
			if err != nil {
				writeSignAuthError(w, http.StatusBadRequest, "invalid timestamp")
				return
			}

			now := time.Now().Unix()
			if ts < now-maxSkewSeconds || ts > now+maxSkewSeconds {
				writeSignAuthError(w, http.StatusUnauthorized, "timestamp expired")
				return
			}

			nonce := r.Header.Get("X-Nonce")
			if nonce == "" {
				writeSignAuthError(w, http.StatusUnauthorized, "missing nonce")
				return
			}
			if len(nonce) > maxNonceLen || bytes.IndexFunc([]byte(nonce), func(r rune) bool {
				return !(r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' || r == '-' || r == '_')
			}) >= 0 {
				writeSignAuthError(w, http.StatusBadRequest, "invalid nonce")
				return
			}

			// Read at most maxBodyBytes+1 so an oversized body is detected
			// (and rejected with 413) instead of being silently truncated and
			// reported as a confusing signature mismatch.
			body, err := io.ReadAll(io.LimitReader(r.Body, maxBodyBytes+1))
			if err != nil {
				writeSignAuthError(w, http.StatusBadRequest, "failed to read request body")
				return
			}
			if len(body) > maxBodyBytes {
				writeSignAuthError(w, http.StatusRequestEntityTooLarge, "request body too large")
				return
			}
			_ = r.Body.Close()

			// Restore body for downstream handlers
			r.Body = io.NopCloser(bytes.NewReader(body))

			mac := hmac.New(sha256.New, []byte(adminSecret))
			writeAdminSignature(mac, r.Method, r.URL.RequestURI(), tsStr, nonce, body)
			expectedSig := hex.EncodeToString(mac.Sum(nil))

			if !hmac.Equal([]byte(sig), []byte(expectedSig)) {
				writeSignAuthError(w, http.StatusUnauthorized, "signature mismatch")
				return
			}

			// Replay protection: a nonce may only be consumed once. The
			// signature already covers the nonce, so it cannot be swapped for
			// a fresh one by an attacker.
			if !nonces.checkAndStore(nonce) {
				writeSignAuthError(w, http.StatusUnauthorized, "nonce already used")
				return
			}

			next.ServeHTTP(w, r)
		})
	}
}

func writeAdminSignature(w io.Writer, method, target, timestamp, nonce string, body []byte) {
	digest := sha256.Sum256(body)
	fmt.Fprintf(w, "xfrp-admin-v2\n%s\n%s\n%s\n%s\n%x", method, target, timestamp, nonce, digest)
}

func writeSignAuthError(w http.ResponseWriter, code int, msg string) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(code)
	_, _ = w.Write([]byte(`{"code":` + strconv.Itoa(code) + `,"msg":"` + msg + `"}`))
}
