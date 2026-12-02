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
	"io"
	"net/http"
	"net/http/httptest"
	"strconv"
	"testing"
	"time"

	"github.com/gorilla/mux"
	"github.com/stretchr/testify/require"
)

const testSecret = "test-admin-secret"

const testSkew = int64(300)

// sign builds a request with the canonical signature for its target.
func sign(t *testing.T, body, nonce string, ts int64, secret string) *http.Request {
	t.Helper()

	req := httptest.NewRequest(http.MethodPost, "/api/v2/admin/config", bytes.NewReader([]byte(body)))
	req.Header.Set("X-Admin-Token", secret)

	if nonce != "" {
		req.Header.Set("X-Nonce", nonce)
	}

	mac := hmac.New(sha256.New, []byte(secret))
	writeAdminSignature(mac, req.Method, req.URL.RequestURI(), strconv.FormatInt(ts, 10), nonce, []byte(body))
	req.Header.Set("X-Signature", hex.EncodeToString(mac.Sum(nil)))
	req.Header.Set("X-Timestamp", strconv.FormatInt(ts, 10))
	return req
}

func newSignedRouter() (*mux.Router, *string) {
	// The handler records the body it observed so tests can assert that the
	// middleware restored the request body after reading it for verification.
	seenBody := ""
	router := mux.NewRouter()
	router.Use(SignAuthMiddleware(testSecret, testSkew))
	router.HandleFunc("/api/v2/admin/config", func(w http.ResponseWriter, r *http.Request) {
		b, _ := io.ReadAll(r.Body)
		seenBody = string(b)
		w.WriteHeader(http.StatusOK)
	}).Methods(http.MethodPost, http.MethodPut, http.MethodGet)
	return router, &seenBody
}

func TestSignAuthNonceRequired(t *testing.T) {
	router, seenBody := newSignedRouter()

	ts := nowUnix()
	req := sign(t, `{"config":{}}`, "", ts, testSecret)
	rec := httptest.NewRecorder()
	router.ServeHTTP(rec, req)

	require.Equal(t, http.StatusUnauthorized, rec.Code)
	require.Empty(t, *seenBody)
}

func TestSignAuthNonceSignatureAcceptedAndBodyRestored(t *testing.T) {
	router, seenBody := newSignedRouter()

	ts := nowUnix()
	req := sign(t, `{"config":{"vhostHTTPPort":8080}}`, "nonce-abc-123", ts, testSecret)
	rec := httptest.NewRecorder()
	router.ServeHTTP(rec, req)

	require.Equal(t, http.StatusOK, rec.Code)
	// The consumed body must be restored for downstream handlers.
	require.JSONEq(t, `{"config":{"vhostHTTPPort":8080}}`, *seenBody)
}

func TestSignAuthNonceReplayRejected(t *testing.T) {
	router, _ := newSignedRouter()

	ts := nowUnix()
	req := sign(t, `{"config":{}}`, "nonce-replay", ts, testSecret)

	// First request passes.
	rec := httptest.NewRecorder()
	router.ServeHTTP(rec, req)
	require.Equal(t, http.StatusOK, rec.Code)

	// Identical replay must be rejected even though timestamp and signature
	// are still valid.
	req2 := sign(t, `{"config":{}}`, "nonce-replay", ts, testSecret)
	rec2 := httptest.NewRecorder()
	router.ServeHTTP(rec2, req2)
	require.Equal(t, http.StatusUnauthorized, rec2.Code)
	require.Contains(t, rec2.Body.String(), "nonce already used")
}

func TestSignAuthNonceTamperRejected(t *testing.T) {
	router, _ := newSignedRouter()

	ts := nowUnix()
	// Attacker swaps the nonce for a fresh one without re-signing: the
	// signature (which covers the original nonce) must not match.
	req := sign(t, `{"config":{}}`, "nonce-original", ts, testSecret)
	req.Header.Set("X-Nonce", "nonce-forged")

	rec := httptest.NewRecorder()
	router.ServeHTTP(rec, req)
	require.Equal(t, http.StatusUnauthorized, rec.Code)
	require.Contains(t, rec.Body.String(), "signature mismatch")
}

func TestSignAuthNonceStrippedFromSignedRequestRejected(t *testing.T) {
	router, _ := newSignedRouter()

	ts := nowUnix()
	req := sign(t, `{"config":{}}`, "nonce-strip", ts, testSecret)
	req.Header.Del("X-Nonce")

	rec := httptest.NewRecorder()
	router.ServeHTTP(rec, req)
	require.Equal(t, http.StatusUnauthorized, rec.Code)
	require.Contains(t, rec.Body.String(), "missing nonce")
}

func TestSignAuthOversizedBodyReturns413(t *testing.T) {
	router, _ := newSignedRouter()

	// Build a signature over a body larger than the limit so the failure can
	// only come from the size check, not from a signature mismatch.
	big := bytes.Repeat([]byte("a"), maxBodyBytes+1)
	ts := nowUnix()
	req := httptest.NewRequest(http.MethodPost, "/api/v2/admin/config", bytes.NewReader(big))
	req.Header.Set("X-Admin-Token", testSecret)
	req.Header.Set("X-Nonce", "oversized")
	mac := hmac.New(sha256.New, []byte(testSecret))
	mac.Write(big)
	mac.Write([]byte(strconv.FormatInt(ts, 10)))
	req.Header.Set("X-Signature", hex.EncodeToString(mac.Sum(nil)))
	req.Header.Set("X-Timestamp", strconv.FormatInt(ts, 10))

	rec := httptest.NewRecorder()
	router.ServeHTTP(rec, req)
	require.Equal(t, http.StatusRequestEntityTooLarge, rec.Code)
	require.Contains(t, rec.Body.String(), "request body too large")
}

func TestSignAuthTimestampExpiredRejected(t *testing.T) {
	router, _ := newSignedRouter()

	ts := nowUnix() - testSkew - 60
	req := sign(t, `{"config":{}}`, "", ts, testSecret)

	rec := httptest.NewRecorder()
	router.ServeHTTP(rec, req)
	require.Equal(t, http.StatusUnauthorized, rec.Code)
	require.Contains(t, rec.Body.String(), "timestamp expired")
}

func TestSignAuthInvalidAdminTokenRejected(t *testing.T) {
	router, _ := newSignedRouter()

	req := sign(t, `{"config":{}}`, "", nowUnix(), "wrong-secret")
	rec := httptest.NewRecorder()
	router.ServeHTTP(rec, req)
	require.Equal(t, http.StatusUnauthorized, rec.Code)
}

func TestSignAuthOverlongNonceRejected(t *testing.T) {
	router, _ := newSignedRouter()

	nonce := string(bytes.Repeat([]byte("n"), maxNonceLen+1))
	req := sign(t, `{"config":{}}`, nonce, nowUnix(), testSecret)
	rec := httptest.NewRecorder()
	router.ServeHTTP(rec, req)
	require.Equal(t, http.StatusBadRequest, rec.Code)
	require.Contains(t, rec.Body.String(), "invalid nonce")
}

func nowUnix() int64 {
	return time.Now().Unix()
}
