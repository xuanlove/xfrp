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
	"encoding/json"
	"errors"
	"fmt"
	"net/http"

	v1 "github.com/fatedier/frp/pkg/config/v1"
	httppkg "github.com/fatedier/frp/pkg/util/http"
	"github.com/fatedier/frp/pkg/util/log"
	"github.com/fatedier/frp/server/http/model"
)

// AdminConfigManager abstracts the config persistence and reload capabilities
// that the admin controller needs from the Service. The Service implements
// this interface.
type AdminConfigManager interface {
	ConfigSnapshot() model.ConfigSnapshot
	CommitConfig(cfg map[string]any, revision int64) (model.ConfigSnapshot, error)
	ValidateConfig(cfg map[string]any) ([]string, error)
	ReloadFromFile() (model.ConfigSnapshot, error)
	ScheduleRestart()
}

// AdminController handles the /api/v2/admin/* endpoints for remote config
// management. These endpoints are protected by HMAC signature auth.
type AdminController struct {
	mgr AdminConfigManager
}

func NewAdminController(mgr AdminConfigManager) *AdminController {
	return &AdminController{
		mgr: mgr,
	}
}

// GET /api/v2/admin/config
func (c *AdminController) APIV2AdminConfigGet(ctx *httppkg.Context) (any, error) {
	// Take a consistent snapshot of the current config instead of reading
	// the live pointer, then mask sensitive fields so secrets such as
	// auth.token and adminAPI.nodeToken are never returned to clients.
	state := c.mgr.ConfigSnapshot()
	cfgMap := serverConfigToMap(&state.Config)
	maskConfig(cfgMap)
	return model.AdminConfigResp{
		Config:          cfgMap,
		Version:         state.PersistedVersion,
		AppliedVersion:  state.AppliedVersion,
		RestartRequired: state.RestartRequired,
	}, nil
}

// PUT /api/v2/admin/config
func (c *AdminController) APIV2AdminConfigPut(ctx *httppkg.Context) (any, error) {
	body, err := ctx.Body()
	if err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, "failed to read request body")
	}

	var req model.AdminConfigUpdateReq
	if err := json.Unmarshal(body, &req); err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, fmt.Sprintf("invalid request body: %v", err))
	}
	if len(req.Config) == 0 {
		return nil, httppkg.NewError(http.StatusBadRequest, "config is empty")
	}

	state, err := c.mgr.CommitConfig(req.Config, req.Version)
	if errors.Is(err, model.ErrConfigTemplateWrite) {
		return nil, httppkg.NewError(http.StatusConflict, "节点配置使用模板，请在节点本机修改")
	}
	if errors.Is(err, model.ErrConfigRevisionConflict) {
		return nil, httppkg.NewError(http.StatusConflict, "配置版本冲突")
	}
	if err != nil {
		log.Warnf("admin API: commit config failed: %v", err)
		return nil, httppkg.NewError(http.StatusBadRequest, "配置更新失败，请检查节点日志")
	}
	config := serverConfigToMap(&state.Config)
	maskConfig(config)

	return model.AdminConfigUpdateResp{
		Version:        state.PersistedVersion,
		AppliedVersion: state.AppliedVersion,
		Config:         config,
		Reload: model.AdminReloadInfo{
			Applied:         true,
			Warnings:        state.Warnings,
			RestartRequired: state.RestartRequired,
		},
	}, nil
}

// POST /api/v2/admin/config/validate
func (c *AdminController) APIV2AdminConfigValidate(ctx *httppkg.Context) (any, error) {
	body, err := ctx.Body()
	if err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, "failed to read request body")
	}

	var req model.AdminValidateReq
	if err := json.Unmarshal(body, &req); err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, fmt.Sprintf("invalid request body: %v", err))
	}
	if len(req.Config) == 0 {
		return nil, httppkg.NewError(http.StatusBadRequest, "config is empty")
	}

	warnings, err := c.mgr.ValidateConfig(req.Config)
	resp := model.AdminValidateResp{
		Valid:    err == nil,
		Warnings: warnings,
	}
	if err != nil {
		resp.Errors = []string{err.Error()}
	}
	return resp, nil
}

// POST /api/v2/admin/reload
func (c *AdminController) APIV2AdminReload(ctx *httppkg.Context) (any, error) {
	// ReloadFromFile already applies the config internally and returns the
	// new version and warnings. Do NOT call ApplyConfig again here.
	state, err := c.mgr.ReloadFromFile()
	if errors.Is(err, model.ErrConfigRevisionConflict) {
		return nil, httppkg.NewError(http.StatusConflict, "配置版本冲突")
	}
	if err != nil {
		log.Warnf("admin API: reload failed: %v", err)
		return nil, httppkg.NewError(http.StatusInternalServerError, "配置重载失败")
	}

	return model.AdminReloadResp{
		Applied:         !state.RestartRequired,
		Version:         state.PersistedVersion,
		AppliedVersion:  state.AppliedVersion,
		RestartRequired: state.RestartRequired,
		Warnings:        state.Warnings,
	}, nil
}

// POST /api/v2/admin/restart
func (c *AdminController) APIV2AdminRestart(ctx *httppkg.Context) (any, error) {
	c.mgr.ScheduleRestart()
	return model.AdminRestartResp{Restarting: true}, nil
}

// serverConfigToMap serializes the ServerConfig to a generic map.
func serverConfigToMap(cfg *v1.ServerConfig) map[string]any {
	if cfg == nil {
		return map[string]any{}
	}
	cfgBytes, err := json.Marshal(cfg)
	if err != nil {
		return map[string]any{}
	}
	var m map[string]any
	if err := json.Unmarshal(cfgBytes, &m); err != nil {
		return map[string]any{}
	}
	return m
}

// maskedValue is the placeholder substituted for sensitive config fields so
// that secrets are never returned by the GET config endpoint.
const maskedValue = "******"

// maskConfig replaces sensitive fields in a serialized server config map
// with a mask placeholder. The config map uses the JSON field names of
// v1.ServerConfig (e.g. "auth", "adminAPI", "webServer", "transport").
//
// Masked fields:
//   - auth.token
//   - adminAPI.nodeToken
//   - xfrpReport.nodeToken
//   - webServer.password
//
// transport.tls.trustedCaFile is a file path, not a secret; it is left in
// place so management UIs can display it.
func maskConfig(m map[string]any) {
	mask := func(section, key string) {
		v, ok := m[section]
		if !ok {
			return
		}
		sm, ok := v.(map[string]any)
		if !ok {
			return
		}
		if _, exists := sm[key]; exists {
			sm[key] = maskedValue
		}
	}

	mask("auth", "token")
	mask("adminAPI", "nodeToken")
	mask("xfrpReport", "nodeToken")
	mask("webServer", "password")
	mask("metricsServer", "password")
	mask("webServer", "token")
}
