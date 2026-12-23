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
	"crypto/sha256"
	"encoding/json"
	"fmt"
	"math"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"strings"
	"time"

	toml "github.com/pelletier/go-toml/v2"

	"github.com/fatedier/frp/pkg/config"
	v1 "github.com/fatedier/frp/pkg/config/v1"
	"github.com/fatedier/frp/pkg/config/v1/validation"
	"github.com/fatedier/frp/pkg/policy/security"
	"github.com/fatedier/frp/pkg/transport"
	"github.com/fatedier/frp/pkg/util/log"
	"github.com/fatedier/frp/pkg/util/util"
	"github.com/fatedier/frp/server/http/model"
)

// SetConfigFilePath records the config file path so the admin API can
// persist and reload configuration.
func (svr *Service) SetConfigFilePath(path string) {
	svr.configUpdateMu.Lock()
	defer svr.configUpdateMu.Unlock()
	svr.configFilePath = path
	svr.rejectedConfigVersion = rejectedConfigRevision(path)
	svr.configDigest = nil
	if values, err := svr.loadConfigFile(); err == nil {
		if data, err := json.Marshal(values.entries); err == nil {
			digest := sha256.Sum256(data)
			svr.configDigest = &digest
		}
	}
}

// ScheduleRestart flushes the HTTP reply before replacing the process.
func (svr *Service) ScheduleRestart() {
	if svr.restartScheduled.CompareAndSwap(false, true) {
		time.AfterFunc(500*time.Millisecond, func() {
			if err := restartProcess(); err != nil {
				log.Errorf("admin API: restart failed: %v", err)
			}
			svr.restartScheduled.Store(false)
		})
	}
}

func (svr *Service) ConfigSnapshot() model.ConfigSnapshot {
	if state := svr.activeConfig.Load(); state != nil {
		return *state
	}
	return model.ConfigSnapshot{
		Config: *svr.cfg, PersistedVersion: svr.cfg.XFrpConfigVersion,
		AppliedVersion: svr.cfg.XFrpConfigVersion, RejectedVersion: svr.rejectedConfigVersion,
	}
}

func (svr *Service) currentConfig() *v1.ServerConfig {
	if state := svr.activeConfig.Load(); state != nil {
		return &state.Config
	}
	return svr.cfg
}

func (svr *Service) GetConfig() v1.ServerConfig {
	return *svr.currentConfig()
}

// CommitConfig validates, persists and publishes a single merged revision.
func (svr *Service) CommitConfig(patch map[string]any, revision int64) (model.ConfigSnapshot, error) {
	svr.configUpdateMu.Lock()
	defer svr.configUpdateMu.Unlock()
	current := svr.ConfigSnapshot()
	if revision < 0 || (revision > 0 && (revision < current.PersistedVersion || revision <= current.RejectedVersion)) {
		return current, model.ErrConfigRevisionConflict
	}
	source, err := svr.loadConfigFile()
	if err != nil {
		return current, err
	}
	before, err := json.Marshal(source.entries)
	if err != nil {
		return current, err
	}
	beforeDigest := sha256.Sum256(before)
	if current.PersistedVersion > 0 && svr.configDigest != nil && beforeDigest != *svr.configDigest {
		// A local edit must be reloaded with its own revision before remote writes.
		return current, model.ErrConfigRevisionConflict
	}
	if revision == 0 {
		revision = current.PersistedVersion
	}
	merged := deepMergeMap(source.entries, patch)
	if revision == current.PersistedVersion && revision > 0 {
		after, err := json.Marshal(merged)
		if err != nil {
			return current, err
		}
		if beforeDigest != sha256.Sum256(after) {
			return current, model.ErrConfigRevisionConflict
		}
		return current, nil
	}
	if source.templated {
		return current, model.ErrConfigTemplateWrite
	}
	merged["xfrpConfigVersion"] = revision
	desired, err := json.Marshal(merged)
	if err != nil {
		return current, err
	}
	cfg, warnings, err := decodeServerConfig(merged)
	if err != nil {
		return current, err
	}

	var data []byte
	switch strings.ToLower(filepath.Ext(svr.configFilePath)) {
	case ".json", ".yaml", ".yml":
		// JSON is valid YAML and preserves the same key/value types.
		data, err = json.MarshalIndent(merged, "", "  ")
	default:
		data, err = toml.Marshal(integralTOMLValues(merged))
	}
	if err != nil {
		return current, fmt.Errorf("encode configuration: %w", err)
	}
	state := svr.prepareConfig(cfg, warnings)
	if state.RestartRequired {
		if err := stageConfigStartup(svr.configFilePath, source.raw, data, revision); err != nil {
			return current, fmt.Errorf("stage startup recovery: %w", err)
		}
	}
	if err := util.AtomicWriteFile(svr.configFilePath, data, 0o600); err != nil {
		return current, fmt.Errorf("persist configuration: %w", err)
	}
	digest := sha256.Sum256(desired)
	svr.configDigest = &digest
	if !state.RestartRequired {
		if err := FinishConfigStartup(svr.configFilePath); err != nil {
			log.Warnf("admin API: clear startup journal: %v", err)
		}
	}
	svr.publishConfig(state)
	return state, nil
}

// JSON decodes numbers in an untyped configuration as float64. TOML needs
// integral values encoded without a decimal point for integer config fields.
func integralTOMLValues(value any) any {
	switch value := value.(type) {
	case map[string]any:
		for key, item := range value {
			value[key] = integralTOMLValues(item)
		}
	case []any:
		for i, item := range value {
			value[i] = integralTOMLValues(item)
		}
	case float64:
		if math.Trunc(value) == value && value >= -0x1p63 && value < 0x1p63 {
			return int64(value)
		}
	}
	return value
}

func (svr *Service) ValidateConfig(patch map[string]any) ([]string, error) {
	svr.configUpdateMu.Lock()
	defer svr.configUpdateMu.Unlock()
	source, err := svr.loadConfigFile()
	if err != nil {
		return nil, err
	}
	_, warnings, err := decodeServerConfig(deepMergeMap(source.entries, patch))
	if err == nil && source.templated {
		return warnings, model.ErrConfigTemplateWrite
	}
	return warnings, err
}

type configFileSnapshot struct {
	raw       []byte
	entries   map[string]any
	templated bool
}

func (svr *Service) loadConfigFile() (configFileSnapshot, error) {
	var source configFileSnapshot
	path := svr.configFilePath
	if path == "" {
		return source, fmt.Errorf("server has no configuration file")
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return source, fmt.Errorf("read existing configuration: %w", err)
	}
	rendered, err := config.RenderWithTemplate(data, config.GetValues())
	if err != nil {
		return source, fmt.Errorf("render existing configuration: %w", err)
	}
	format := strings.TrimPrefix(strings.ToLower(filepath.Ext(path)), ".")
	if err := config.LoadConfigure(rendered, &source.entries, false, format); err != nil {
		return source, fmt.Errorf("decode existing configuration: %w", err)
	}
	source.raw = data
	source.templated = !bytes.Equal(data, rendered)
	return source, nil
}

func decodeServerConfig(values map[string]any) (v1.ServerConfig, []string, error) {
	var cfg v1.ServerConfig
	data, err := json.Marshal(values)
	if err != nil {
		return cfg, nil, err
	}
	if err := config.LoadConfigure(data, &cfg, true, "json"); err != nil {
		return cfg, nil, err
	}
	if err := cfg.Complete(); err != nil {
		return cfg, nil, err
	}
	tls := cfg.Transport.TLS
	if (tls.CertFile == "") != (tls.KeyFile == "") {
		return cfg, nil, fmt.Errorf("transport TLS requires both a certificate and a private key")
	}
	if tls.CertFile != "" || tls.TrustedCaFile != "" {
		if _, err := transport.NewServerTLSConfig(tls.CertFile, tls.KeyFile, tls.TrustedCaFile); err != nil {
			return cfg, nil, fmt.Errorf("load transport TLS settings: %w", err)
		}
	}
	validator := validation.NewConfigValidator(security.NewUnsafeFeatures(nil))
	warning, err := validator.ValidateServerConfig(&cfg)
	if err != nil {
		return cfg, nil, err
	}
	if warning != nil {
		return cfg, []string{warning.Error()}, nil
	}
	return cfg, nil, nil
}

// protectedEmptyKeys are credential/installation fields that the management
// backend is never authorized to manage. Empty-string values for these keys
// are skipped during merge so a pushed config cannot wipe them. Other string
// fields (e.g. subDomainHost) may legitimately be cleared to an empty value.
// adminAPI.nodeToken and xfrpReport.nodeToken are included so a pushed empty
// value cannot blank them in the config file: in-memory ApplyConfig preserves
// them, but a restart would reload the wiped file and silently disable the
// admin API / heartbeat reporting.
var protectedEmptyKeys = map[string]bool{
	"auth.token":             true,
	"webServer.addr":         true,
	"webServer.user":         true,
	"webServer.password":     true,
	"metricsServer.password": true,
	"webServer.token":        true,
	"adminAPI.nodeToken":     true,
	"xfrpReport.nodeToken":   true,
}

// maskedValue is the placeholder substituted for sensitive config fields by
// the admin API GET endpoint (see maskConfig in server/http). A pushed/pulled
// config carrying this placeholder must never override the real secret, so
// the merge and apply paths skip it for the protected keys below.
const maskedValue = "******"

// protectedMaskKeys are sensitive fields that must not be overwritten by the
// masked placeholder value ("******") during config merge/apply. These mirror
// the fields masked by the GET /api/v2/admin/config endpoint.
var protectedMaskKeys = map[string]bool{
	"auth.token":             true,
	"adminAPI.nodeToken":     true,
	"xfrpReport.nodeToken":   true,
	"webServer.password":     true,
	"metricsServer.password": true,
	"webServer.token":        true,
}

// deepMergeMap recursively merges src into dst. For keys present in both:
//   - If both values are maps, they are recursively merged.
//   - If the source value is an empty string for a protected key
//     (see protectedEmptyKeys), it is skipped to preserve installation-
//     specific fields (e.g. auth.token, webServer.password) that the
//     management backend is not authorized to manage.
//   - If the source value is the masked placeholder ("******") for a
//     protected key (see protectedMaskKeys), it is skipped to prevent a
//     previously pulled (masked) config from overwriting the real secret.
//   - Otherwise, the source value overrides the destination.
//
// Keys present only in dst are preserved.
func deepMergeMap(dst, src map[string]any) map[string]any {
	return deepMergeMapAt(dst, src, "")
}

func deepMergeMapAt(dst, src map[string]any, path string) map[string]any {
	if dst == nil {
		dst = make(map[string]any)
	}
	cert, _ := dst["certFile"].(string)
	key, _ := dst["keyFile"].(string)
	hasTransportTLS := path == "transport.tls" && cert != "" && key != ""
	for k, srcVal := range src {
		if hasTransportTLS {
			if k == "force" && dst["force"] == true {
				continue // Preserve the installer TLS requirement across legacy config pulls.
			}
			if (k == "certFile" || k == "keyFile") && (srcVal == nil || srcVal == "") {
				continue
			}
		}
		if path == "" && k == "xfrpConfigVersion" {
			continue // Only the revision envelope can change this field.
		}
		childPath := k
		if path != "" {
			childPath = path + "." + k
		}
		if srcMap, ok := srcVal.(map[string]any); ok {
			dstMap, exists := dst[k].(map[string]any)
			merged := deepMergeMapAt(dstMap, srcMap, childPath)
			if exists || len(merged) != 0 {
				dst[k] = merged
			}
		} else if srcVal == nil {
			// Rollbacks reset managed leaves and preserve local settings.
			_, isSection := dst[k].(map[string]any)
			if isSection || protectedEmptyKeys[childPath] || protectedMaskKeys[childPath] {
				continue
			}
			delete(dst, k)
		} else if s, ok := srcVal.(string); ok && s == "" && protectedEmptyKeys[childPath] {
			continue
		} else if s, ok := srcVal.(string); ok && s == maskedValue && protectedMaskKeys[childPath] {
			continue
		} else {
			dst[k] = srcVal
		}
	}
	return dst
}

// keepStartupSetting keeps the active setting aligned with the resources
// created at startup while leaving the new setting in the file for restart.
func keepStartupSetting[T any](warnings *[]string, name string, setting *T, startup T) {
	if !reflect.DeepEqual(*setting, startup) {
		*warnings = append(*warnings, name+" changed but requires restart to take effect")
		*setting = startup
	}
}

func (svr *Service) prepareConfig(cfg v1.ServerConfig, validationWarnings []string) model.ConfigSnapshot {
	startup := svr.cfg
	var warnings []string
	keepStartupSetting(&warnings, "bindAddr", &cfg.BindAddr, startup.BindAddr)
	keepStartupSetting(&warnings, "bindPort", &cfg.BindPort, startup.BindPort)
	keepStartupSetting(&warnings, "proxyBindAddr", &cfg.ProxyBindAddr, startup.ProxyBindAddr)
	keepStartupSetting(&warnings, "kcpBindPort", &cfg.KCPBindPort, startup.KCPBindPort)
	keepStartupSetting(&warnings, "quicBindPort", &cfg.QUICBindPort, startup.QUICBindPort)
	keepStartupSetting(&warnings, "vhostHTTPPort", &cfg.VhostHTTPPort, startup.VhostHTTPPort)
	keepStartupSetting(&warnings, "vhostHTTPTimeout", &cfg.VhostHTTPTimeout, startup.VhostHTTPTimeout)
	keepStartupSetting(&warnings, "vhostHTTPSPort", &cfg.VhostHTTPSPort, startup.VhostHTTPSPort)
	keepStartupSetting(&warnings, "tcpmuxHTTPConnectPort", &cfg.TCPMuxHTTPConnectPort, startup.TCPMuxHTTPConnectPort)
	keepStartupSetting(&warnings, "tcpmuxPassthrough", &cfg.TCPMuxPassthrough, startup.TCPMuxPassthrough)
	keepStartupSetting(&warnings, "sshTunnelGateway", &cfg.SSHTunnelGateway, startup.SSHTunnelGateway)
	keepStartupSetting(&warnings, "webServer", &cfg.WebServer, startup.WebServer)
	keepStartupSetting(&warnings, "metricsServer", &cfg.MetricsServer, startup.MetricsServer)
	keepStartupSetting(&warnings, "auth", &cfg.Auth, startup.Auth)
	keepStartupSetting(&warnings, "adminAPI", &cfg.AdminAPI, startup.AdminAPI)
	keepStartupSetting(&warnings, "xfrpReport", &cfg.XFrpReport, startup.XFrpReport)
	keepStartupSetting(&warnings, "httpPlugins", &cfg.HTTPPlugins, startup.HTTPPlugins)
	keepStartupSetting(&warnings, "transport.tls", &cfg.Transport.TLS, startup.Transport.TLS)
	keepStartupSetting(&warnings, "transport.quic", &cfg.Transport.QUIC, startup.Transport.QUIC)
	keepStartupSetting(&warnings, "transport.tcpKeepalive", &cfg.Transport.TCPKeepAlive, startup.Transport.TCPKeepAlive)
	keepStartupSetting(&warnings, "custom404Page", &cfg.Custom404Page, startup.Custom404Page)
	keepStartupSetting(&warnings, "natholeAnalysisDataReserveHours", &cfg.NatHoleAnalysisDataReserveHours, startup.NatHoleAnalysisDataReserveHours)
	keepStartupSetting(&warnings, "enablePrometheus", &cfg.EnablePrometheus, startup.EnablePrometheus)
	keepStartupSetting(&warnings, "log", &cfg.Log, startup.Log)
	keepStartupSetting(&warnings, "pidFile", &cfg.PidFile, startup.PidFile)

	state := model.ConfigSnapshot{
		Config: cfg, PersistedVersion: cfg.XFrpConfigVersion,
		AppliedVersion:  cfg.XFrpConfigVersion,
		RejectedVersion: svr.rejectedConfigVersion,
		RestartRequired: len(warnings) > 0,
		Warnings:        append(validationWarnings, warnings...),
	}
	if state.RestartRequired {
		state.AppliedVersion = svr.ConfigSnapshot().AppliedVersion
		state.Config.XFrpConfigVersion = state.AppliedVersion
	}
	return state
}

func (svr *Service) publishConfig(state model.ConfigSnapshot) {
	if !slices.Equal(svr.currentConfig().AllowPorts, state.Config.AllowPorts) {
		svr.rc.TCPPortManager.SetAllowedPorts(state.Config.AllowPorts)
		svr.rc.UDPPortManager.SetAllowedPorts(state.Config.AllowPorts)
	}
	svr.activeConfig.Store(&state)
	log.Infof("admin API: saved configuration revision=%d, restart required=%t", state.PersistedVersion, state.RestartRequired)
}

func (svr *Service) ReloadFromFile() (model.ConfigSnapshot, error) {
	svr.configUpdateMu.Lock()
	defer svr.configUpdateMu.Unlock()
	current := svr.ConfigSnapshot()
	values, err := svr.loadConfigFile()
	if err != nil {
		return current, err
	}
	cfg, warnings, err := decodeServerConfig(values.entries)
	if err != nil {
		return current, err
	}
	desired, err := json.Marshal(values.entries)
	if err != nil {
		return current, err
	}
	digest := sha256.Sum256(desired)
	if cfg.XFrpConfigVersion < current.PersistedVersion ||
		(cfg.XFrpConfigVersion == current.PersistedVersion && current.PersistedVersion > 0 &&
			svr.configDigest != nil && digest != *svr.configDigest) {
		return current, model.ErrConfigRevisionConflict
	}
	svr.configDigest = &digest
	state := svr.prepareConfig(cfg, warnings)
	svr.publishConfig(state)
	return state, nil
}
