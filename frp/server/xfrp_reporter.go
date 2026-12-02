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

package server

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"math/rand"
	"net/http"
	"strconv"
	"strings"
	"time"

	v1 "github.com/fatedier/frp/pkg/config/v1"
	modelmetrics "github.com/fatedier/frp/pkg/metrics"
	"github.com/fatedier/frp/pkg/metrics/mem"
	"github.com/fatedier/frp/pkg/util/log"
	"github.com/fatedier/frp/pkg/util/version"
	"github.com/fatedier/frp/server/http/model"
)

// ServerConfigProvider returns a snapshot copy of the current server config.
// It is implemented by *Service, which guards the config with a RWMutex so
// callers can read the snapshot without racing with ApplyConfig.
type ServerConfigProvider interface {
	GetConfig() v1.ServerConfig
}

// ServerConfigApplier persists and applies a config map received from the
// XFrp management backend. It is implemented by *Service. The reporter uses
// it to pull and apply the latest config when it detects that the backend
// config_version is ahead of the local version.
type ServerConfigApplier interface {
	ConfigSnapshot() model.ConfigSnapshot
	CommitConfig(cfg map[string]any, revision int64) (model.ConfigSnapshot, error)
	ScheduleRestart()
}

// DashboardTokenUpdater hot-swaps the dashboard authentication token in
// memory. It is implemented by *Service. The reporter uses it to apply
// a new dashboard_token received via heartbeat responses without writing
// to the config file.
//
// DashboardEnabled reports whether the frps dashboard web server is
// running. When it is not, token updates are no-ops and the reporter
// skips them to avoid emitting misleading "token updated" log lines on
// every heartbeat.
type DashboardTokenUpdater interface {
	UpdateDashboardToken(token string)
	GetDashboardToken() string
	DashboardEnabled() bool
}

// XFrpReporter periodically reports frps status (heartbeat) to an XFrp
// management backend. It is the sending side of the P2 heartbeat chain;
// the receiving side is the ThinkPHP NodeReport controller.
//
// The reporter is disabled unless cfg.XFrpReport.Enable is true. When
// enabled it performs an initial register call on Start, then posts
// heartbeat snapshots at the configured interval until the context is
// canceled.
type XFrpReporter struct {
	provider ServerConfigProvider

	// applier persists and applies config pulled from the backend when the
	// backend config_version is ahead of the local version. May be nil if
	// the caller does not support config pull (e.g. in tests).
	applier ServerConfigApplier

	// tokenUpdater hot-swaps the dashboard token in memory when the backend
	// sends a new dashboard_token via heartbeat. May be nil if the caller
	// does not support dashboard token hot-reload.
	tokenUpdater DashboardTokenUpdater

	// serverInfoFn returns the current server stats snapshot. It is
	// abstracted so tests can inject deterministic data.
	serverInfoFn func() xfrpServerInfo

	httpClient *http.Client
}

// xfrpServerInfo is the payload posted to /api/nodes/heartbeat. It
// mirrors the fields accepted by the ThinkPHP NodeReport controller.
type xfrpServerInfo struct {
	Version               string           `json:"version"`
	BindPort              int              `json:"bindPort"`
	VhostHTTPPort         int              `json:"vhostHTTPPort"`
	VhostHTTPSPort        int              `json:"vhostHTTPSPort"`
	TCPMuxHTTPConnectPort int              `json:"tcpmuxHTTPConnectPort"`
	KCPBindPort           int              `json:"kcpBindPort"`
	QUICBindPort          int              `json:"quicBindPort"`
	SubdomainHost         string           `json:"subdomainHost"`
	MaxPoolCount          int64            `json:"maxPoolCount"`
	MaxPortsPerClient     int64            `json:"maxPortsPerClient"`
	HeartbeatTimeout      int64            `json:"heartbeatTimeout"`
	TLSForce              bool             `json:"tlsForce"`
	TotalTrafficIn        int64            `json:"totalTrafficIn"`
	TotalTrafficOut       int64            `json:"totalTrafficOut"`
	CurConns              int64            `json:"curConns"`
	ClientCounts          int64            `json:"clientCounts"`
	ProxyTypeCounts       map[string]int64 `json:"proxyTypeCounts"`
}

// xfrpAPIResponse is the envelope returned by all XFrp management API
// endpoints: {"code":0,"msg":"success","data":{...}}. The actual payload
// lives under "data"; the reporter decodes the envelope first and then
// unmarshals "data" into the caller-provided target. This is required
// because the ThinkPHP success() helper wraps every response in this
// three-field envelope — decoding the inner structs directly against the
// top level yields zero values for every field.
type xfrpAPIResponse struct {
	Code int             `json:"code"`
	Msg  string          `json:"msg"`
	Data json.RawMessage `json:"data"`
}

// decodeAPIResponse parses the {code,msg,data} envelope from body and
// unmarshals the inner "data" into out. A non-zero code is treated as an
// API-level error. When out is nil or "data" is empty, only the envelope
// validity is checked.
func decodeAPIResponse(body []byte, out any) error {
	var env xfrpAPIResponse
	if err := json.Unmarshal(body, &env); err != nil {
		return fmt.Errorf("decode envelope: %w", err)
	}
	if env.Code != 0 {
		return fmt.Errorf("api error: code=%d msg=%s", env.Code, env.Msg)
	}
	if out != nil && len(env.Data) > 0 {
		if err := json.Unmarshal(env.Data, out); err != nil {
			return fmt.Errorf("decode data: %w", err)
		}
	}
	return nil
}

// xfrpRegisterResp is the payload under the "data" field of the
// /api/nodes/register response.
type xfrpRegisterResp struct {
	OK             bool   `json:"ok"`
	ConfigVersion  int64  `json:"config_version"`
	DashboardToken string `json:"dashboard_token"`
}

// xfrpHeartbeatResp is the payload under the "data" field of the heartbeat
// response. The backend echoes back the latest config_version so the
// reporter can detect drift and pull the newest config. It also carries the
// current dashboard_token so the reporter can hot-swap it in memory without
// writing to the config file.
type xfrpHeartbeatResp struct {
	OK             bool   `json:"ok"`
	LatestVersion  int64  `json:"latest_version"`
	DashboardToken string `json:"dashboard_token"`
}

// xfrpConfigPullResp is the payload under the "data" field of the
// /api/nodes/config-pull response. The actual server config map lives under
// "config"; "config_version" is reported separately so the reporter can
// persist the version alongside the config.
type xfrpConfigPullResp struct {
	ConfigVersion int64          `json:"config_version"`
	Config        map[string]any `json:"config"`
}

// NewXFrpReporter builds a reporter for the given config provider. Returns
// nil when reporting is disabled, so callers can simply do `if r := ...; r
// != nil { go r.Run(ctx) }`.
//
// applier is used to pull and apply config when the backend config_version
// is ahead of the local version. Pass nil if config pull is not needed.
//
// tokenUpdater is used to hot-swap the dashboard token when the backend
// sends a new dashboard_token via heartbeat. Pass nil if not needed.
func NewXFrpReporter(provider ServerConfigProvider, applier ServerConfigApplier, tokenUpdater DashboardTokenUpdater) *XFrpReporter {
	if provider == nil {
		return nil
	}
	cfg := provider.GetConfig()
	if !cfg.XFrpReport.Enable {
		return nil
	}
	// Make sure the in-memory metrics collector is registered so
	// GetServer() returns live data even when the dashboard web server
	// is not enabled.
	modelmetrics.EnableMem()
	return &XFrpReporter{
		provider:     provider,
		applier:      applier,
		tokenUpdater: tokenUpdater,
		serverInfoFn: defaultServerInfoFn(provider),
		httpClient: &http.Client{
			Timeout:       10 * time.Second,
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		},
	}
}

// Run blocks until ctx is canceled, posting register once at startup and
// then heartbeats every IntervalSeconds (±20% jitter, with exponential
// backoff after consecutive failures). It never returns an error; all
// failures are logged and retried on the next tick.
func (r *XFrpReporter) Run(ctx context.Context) {
	if r == nil {
		return
	}
	r.register(ctx)

	cfg := r.provider.GetConfig()
	base := time.Duration(cfg.XFrpReport.IntervalSeconds) * time.Second
	if base <= 0 {
		base = 30 * time.Second
	}

	// A Timer (not a Ticker) is used because the interval varies: jitter
	// on success, exponential backoff after failures.
	timer := time.NewTimer(jitteredInterval(base))
	defer timer.Stop()

	log.Infof("xfrp reporter: heartbeat every ~%s (±20%%) to %s", base, cfg.XFrpReport.APIBaseURL)

	failures := 0
	for {
		select {
		case <-ctx.Done():
			log.Infof("xfrp reporter: stopped")
			return
		case <-timer.C:
			if r.heartbeat(ctx) {
				failures = 0
			} else {
				failures++
			}
			next := nextReportInterval(base, failures)
			if failures > 0 {
				log.Warnf("xfrp reporter: %d consecutive heartbeat failures, next attempt in %s", failures, next)
			}
			timer.Reset(next)
		}
	}
}

// register posts the initial registration to
// {APIBaseURL}/api/nodes/register. It reports whether the call succeeded;
// failures are logged by the caller-side retry logic (the first heartbeat
// serves as the retry).
func (r *XFrpReporter) register(ctx context.Context) bool {
	cfg := r.provider.GetConfig()
	body := map[string]any{
		"node_name":    cfg.XFrpReport.NodeName,
		"frps_version": version.Full(),
		"server_info":  r.serverInfoFn(),
		"reported_at":  time.Now().Unix(),
	}
	if r.applier != nil {
		state := r.applier.ConfigSnapshot()
		body["persisted_config_version"] = state.PersistedVersion
		if state.RejectedVersion > state.PersistedVersion {
			body["rejected_config_version"] = state.RejectedVersion
		}
		if !state.RestartRequired {
			body["applied_config_version"] = state.AppliedVersion
		}
	}
	var resp xfrpRegisterResp
	if err := r.post(ctx, "/api/nodes/register", body, &resp); err != nil {
		log.Warnf("xfrp reporter: register failed: %v", err)
		return false
	}
	log.Infof("xfrp reporter: registered, backend config_version=%d", resp.ConfigVersion)
	r.maybePullConfig(ctx, resp.ConfigVersion)
	r.maybeUpdateDashboardToken(resp.DashboardToken)
	return true
}

// heartbeat posts a status snapshot to {APIBaseURL}/api/nodes/heartbeat.
// It reports whether the heartbeat call itself succeeded (config pull /
// dashboard token update failures are logged separately and do not count).
func (r *XFrpReporter) heartbeat(ctx context.Context) bool {
	info := r.serverInfoFn()
	body := map[string]any{
		"server_info":       info,
		"clients_count":     info.ClientCounts,
		"proxies_count":     sumProxyCounts(info.ProxyTypeCounts),
		"traffic_in":        info.TotalTrafficIn,
		"traffic_out":       info.TotalTrafficOut,
		"proxy_type_counts": info.ProxyTypeCounts,
		"reported_at":       time.Now().Unix(),
	}
	if r.applier != nil {
		state := r.applier.ConfigSnapshot()
		body["persisted_config_version"] = state.PersistedVersion
		if state.RejectedVersion > state.PersistedVersion {
			body["rejected_config_version"] = state.RejectedVersion
		}
		if !state.RestartRequired {
			body["applied_config_version"] = state.AppliedVersion
		}
	}
	var resp xfrpHeartbeatResp
	if err := r.post(ctx, "/api/nodes/heartbeat", body, &resp); err != nil {
		log.Warnf("xfrp reporter: heartbeat failed: %v", err)
		return false
	}
	r.maybePullConfig(ctx, resp.LatestVersion)
	r.maybeUpdateDashboardToken(resp.DashboardToken)
	return true
}

// maybeUpdateDashboardToken hot-swaps the in-memory dashboard token when the
// backend sends a non-empty dashboard_token that differs from the current
// one. When the backend sends an empty string, the local config-file token is
// kept as-is (fallback). This never writes to the config file — the token
// lives only in memory and is refreshed on each heartbeat.
func (r *XFrpReporter) maybeUpdateDashboardToken(remoteToken string) {
	if r.tokenUpdater == nil {
		return
	}
	// Empty remote token means the backend has not configured a dashboard
	// token. Keep the current (possibly local config-file) token as fallback.
	if remoteToken == "" {
		return
	}
	// When the frps dashboard web server is not enabled, there is nowhere
	// to apply the token. Skip silently instead of logging a misleading
	// "token updated" line on every heartbeat.
	if !r.tokenUpdater.DashboardEnabled() {
		return
	}
	current := r.tokenUpdater.GetDashboardToken()
	if remoteToken == current {
		return
	}
	r.tokenUpdater.UpdateDashboardToken(remoteToken)
	log.Infof("xfrp reporter: dashboard token updated via heartbeat (old_len=%d, new_len=%d)",
		len(current), len(remoteToken))
}

// maybePullConfig pulls and applies the latest config from the backend when
// the backend version is strictly greater than the local version. It is a
// no-op when the reporter has no applier or the versions are in sync.
func (r *XFrpReporter) maybePullConfig(ctx context.Context, backendVersion int64) {
	if r.applier == nil || backendVersion <= 0 {
		return
	}
	state := r.applier.ConfigSnapshot()
	local := state.PersistedVersion
	if backendVersion == local && state.RestartRequired {
		// The backend knows the saved revision. Recover a lost restart request.
		r.applier.ScheduleRestart()
	}
	if backendVersion <= max(local, state.RejectedVersion) {
		return
	}
	log.Infof("xfrp reporter: backend config_version=%d ahead of local=%d, pulling", backendVersion, local)
	if err := r.pullConfig(ctx); err != nil {
		log.Warnf("xfrp reporter: pull config failed: %v", err)
		return
	}
	log.Infof("xfrp reporter: config pulled, persisted version=%d", r.applier.ConfigSnapshot().PersistedVersion)
}

// pullConfig fetches the latest server config from
// {APIBaseURL}/api/nodes/config-pull and applies it via the applier. The
// response is a {code,msg,data} envelope whose "data" field carries both
// config_version and the config map; only the inner "config" map is
// persisted and applied.
func (r *XFrpReporter) pullConfig(ctx context.Context) error {
	var resp xfrpConfigPullResp
	if err := r.get(ctx, "/api/nodes/config-pull", &resp); err != nil {
		return fmt.Errorf("fetch config: %w", err)
	}
	if len(resp.Config) == 0 {
		return fmt.Errorf("backend returned empty config")
	}
	if resp.ConfigVersion <= 0 {
		return fmt.Errorf("backend returned an invalid configuration revision")
	}
	state, err := r.applier.CommitConfig(resp.Config, resp.ConfigVersion)
	if err != nil {
		return fmt.Errorf("commit config: %w", err)
	} else if len(state.Warnings) > 0 {
		log.Warnf("xfrp reporter: configuration saved with warnings: %v", state.Warnings)
	}
	if state.RestartRequired {
		r.applier.ScheduleRestart()
	}
	return nil
}

// reportAuthHeaders returns the (tokenHeader, idHeader) pair used to
// authenticate heartbeat requests against the XFrp backend. Self-operated
// nodes ("private") use X-Node-Token / X-Node-Id and are resolved against
// xfrp_nodes; public nodes use X-Public-Node-Token / X-Public-Node-Id and
// are resolved against xfrp_public_nodes.
func reportAuthHeaders(cfg v1.ServerConfig) (string, string) {
	if cfg.XFrpReport.NodeType == "public" {
		return "X-Public-Node-Token", "X-Public-Node-Id"
	}
	return "X-Node-Token", "X-Node-Id"
}

// setReportAuthHeaders attaches the node authentication headers to req based
// on the configured node type.
func setReportAuthHeaders(req *http.Request, cfg v1.ServerConfig) {
	tokenHeader, idHeader := reportAuthHeaders(cfg)
	req.Header.Set(tokenHeader, cfg.XFrpReport.NodeToken)
	if cfg.XFrpReport.NodeId > 0 {
		req.Header.Set(idHeader, strconv.FormatInt(cfg.XFrpReport.NodeId, 10))
	}
}

// post sends a JSON POST to path under APIBaseURL with the node auth headers
// and decodes the JSON response into out. It is safe to reuse across
// goroutines because http.Client is goroutine-safe.
func (r *XFrpReporter) post(ctx context.Context, path string, body any, out any) error {
	cfg := r.provider.GetConfig()
	base := strings.TrimRight(cfg.XFrpReport.APIBaseURL, "/")
	if base == "" {
		return fmt.Errorf("xfrpReport.apiBaseURL is empty")
	}
	url := base + path

	buf, err := json.Marshal(body)
	if err != nil {
		return fmt.Errorf("marshal body: %w", err)
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, url, bytes.NewReader(buf))
	if err != nil {
		return fmt.Errorf("build request: %w", err)
	}
	req.Header.Set("Content-Type", "application/json")
	setReportAuthHeaders(req, cfg)

	resp, err := r.httpClient.Do(req)
	if err != nil {
		return fmt.Errorf("http call: %w", err)
	}
	defer resp.Body.Close()

	respBytes, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if resp.StatusCode >= 400 {
		return fmt.Errorf("http %d: %s", resp.StatusCode, string(respBytes))
	}
	// The XFrp API wraps payloads in a {code,msg,data} envelope. Decode
	// the envelope and unmarshal the inner "data" into out. Surface
	// decode errors instead of ignoring them so a malformed response does
	// not silently leave out at zero values.
	if out != nil {
		if err := decodeAPIResponse(respBytes, out); err != nil {
			return err
		}
	}
	return nil
}

// get sends a JSON GET to path under APIBaseURL with the node auth headers
// and decodes the JSON response into out.
func (r *XFrpReporter) get(ctx context.Context, path string, out any) error {
	cfg := r.provider.GetConfig()
	base := strings.TrimRight(cfg.XFrpReport.APIBaseURL, "/")
	if base == "" {
		return fmt.Errorf("xfrpReport.apiBaseURL is empty")
	}
	url := base + path

	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return fmt.Errorf("build request: %w", err)
	}
	setReportAuthHeaders(req, cfg)

	resp, err := r.httpClient.Do(req)
	if err != nil {
		return fmt.Errorf("http call: %w", err)
	}
	defer resp.Body.Close()

	respBytes, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if resp.StatusCode >= 400 {
		return fmt.Errorf("http %d: %s", resp.StatusCode, string(respBytes))
	}
	// Same {code,msg,data} envelope handling as post().
	if out != nil {
		if err := decodeAPIResponse(respBytes, out); err != nil {
			return err
		}
	}
	return nil
}

// defaultServerInfoFn returns a closure that reads a consistent config
// snapshot from the provider and the live stats from the in-memory
// metrics collector. The closure is used as serverInfoFn so tests can
// replace it.
func defaultServerInfoFn(provider ServerConfigProvider) func() xfrpServerInfo {
	return func() xfrpServerInfo {
		cfg := provider.GetConfig()
		stats := mem.StatsCollector.GetServer()
		return xfrpServerInfo{
			Version:               version.Full(),
			BindPort:              cfg.BindPort,
			VhostHTTPPort:         cfg.VhostHTTPPort,
			VhostHTTPSPort:        cfg.VhostHTTPSPort,
			TCPMuxHTTPConnectPort: cfg.TCPMuxHTTPConnectPort,
			KCPBindPort:           cfg.KCPBindPort,
			QUICBindPort:          cfg.QUICBindPort,
			SubdomainHost:         cfg.SubDomainHost,
			MaxPoolCount:          cfg.Transport.MaxPoolCount,
			MaxPortsPerClient:     cfg.MaxPortsPerClient,
			HeartbeatTimeout:      cfg.Transport.HeartbeatTimeout,
			TLSForce:              cfg.Transport.TLS.Force,
			TotalTrafficIn:        stats.TotalTrafficIn,
			TotalTrafficOut:       stats.TotalTrafficOut,
			CurConns:              stats.CurConns,
			ClientCounts:          stats.ClientCounts,
			ProxyTypeCounts:       stats.ProxyTypeCounts,
		}
	}
}

// maxReportBackoff caps the exponential heartbeat backoff so an
// unreachable backend does not silence the reporter for too long.
const maxReportBackoff = 10 * time.Minute

// jitterFraction is the ± fraction applied to the base heartbeat interval.
// A fleet of nodes configured with the same interval would otherwise hit
// the backend in lockstep and create periodic load spikes.
const jitterFraction = 0.2

// jitteredInterval returns base with ±jitterFraction random jitter.
func jitteredInterval(base time.Duration) time.Duration {
	factor := 1 + (2*rand.Float64()-1)*jitterFraction
	return time.Duration(float64(base) * factor)
}

// nextReportInterval returns the wait before the next heartbeat attempt.
//   - after a success (consecutiveFailures == 0): base ± 20% jitter;
//   - after failures: base * 2^consecutiveFailures, capped at
//     maxReportBackoff, so a down backend is polled progressively less
//     often instead of generating warn logs at full rate.
func nextReportInterval(base time.Duration, consecutiveFailures int) time.Duration {
	if consecutiveFailures <= 0 {
		return jitteredInterval(base)
	}
	shift := consecutiveFailures
	if shift > 20 {
		shift = 20 // guard against overflow; backoff is capped anyway
	}
	backoff := base * time.Duration(int64(1)<<shift)
	if backoff <= 0 || backoff > maxReportBackoff {
		return maxReportBackoff
	}
	return backoff
}

// sumProxyCounts returns the total number of proxies across all types.
func sumProxyCounts(counts map[string]int64) int64 {
	var total int64
	for _, n := range counts {
		total += n
	}
	return total
}
