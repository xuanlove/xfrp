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

package model

import (
	"errors"

	v1 "github.com/fatedier/frp/pkg/config/v1"
)

var (
	ErrConfigRevisionConflict = errors.New("configuration revision conflicts with the persisted revision")
	ErrConfigTemplateWrite    = errors.New("configuration uses templates; edit the source file locally to preserve template expressions")
)

// ConfigSnapshot describes one published revision and the last fully applied revision.
type ConfigSnapshot struct {
	Config           v1.ServerConfig
	PersistedVersion int64
	AppliedVersion   int64
	RejectedVersion  int64
	RestartRequired  bool
	Warnings         []string
}

// AdminConfigResp is the response for GET /api/v2/admin/config.
// It returns the current server configuration (common section only).
type AdminConfigResp struct {
	AppliedVersion  int64          `json:"applied_version"`
	Config          map[string]any `json:"config"`
	Version         int64          `json:"version"`
	RestartRequired bool           `json:"restart_required"`
}

// AdminConfigUpdateReq is the request body for PUT /api/v2/admin/config.
type AdminConfigUpdateReq struct {
	Config  map[string]any `json:"config"`
	Version int64          `json:"version,omitempty"`
}

// AdminConfigUpdateResp is the response for a successful config update.
type AdminConfigUpdateResp struct {
	Version        int64           `json:"version"`
	AppliedVersion int64           `json:"applied_version"`
	Config         map[string]any  `json:"config"`
	Reload         AdminReloadInfo `json:"reload"`
}

// AdminReloadInfo describes what happened during a reload after config push.
type AdminReloadInfo struct {
	// Applied indicates whether the in-memory config was updated.
	Applied bool `json:"applied"`
	// Warnings contains non-fatal issues (e.g. fields that require restart).
	Warnings        []string `json:"warnings,omitempty"`
	RestartRequired bool     `json:"restart_required"`
}

// AdminValidateReq is the request body for POST /api/v2/admin/config/validate.
type AdminValidateReq struct {
	Config map[string]any `json:"config"`
}

// AdminValidateResp is the response for config validation.
type AdminValidateResp struct {
	Valid    bool     `json:"valid"`
	Errors   []string `json:"errors,omitempty"`
	Warnings []string `json:"warnings,omitempty"`
}

// AdminReloadResp is the response for POST /api/v2/admin/reload.
type AdminReloadResp struct {
	AppliedVersion  int64    `json:"applied_version"`
	RestartRequired bool     `json:"restart_required"`
	Applied         bool     `json:"applied"`
	Version         int64    `json:"version"`
	Warnings        []string `json:"warnings,omitempty"`
}

// AdminRestartResp is the response for POST /api/v2/admin/restart.
// The process restart is asynchronous: the HTTP response is flushed before
// the process is re-executed, so the client may not be able to read a
// follow-up response from the old process.
type AdminRestartResp struct {
	Restarting bool `json:"restarting"`
}
