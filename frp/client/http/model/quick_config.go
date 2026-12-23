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

import "github.com/fatedier/frp/client/configmgmt"

// QuickConfigFetchRequest is the request body for POST /api/config/fetch.
// It tells frpc to contact an XFrp management backend to pull the common
// section configuration for a specific node.
type QuickConfigFetchRequest struct {
	// APIBaseURL is the base URL of the XFrp management backend,
	// e.g. "http://127.0.0.1:8765/api".
	APIBaseURL string `json:"api_base_url"`
	// NodeID is the node ID to fetch configuration for.
	NodeID int `json:"node_id"`
	// NodeToken is the optional authentication token for private nodes.
	NodeToken string `json:"node_token,omitempty"`
	// IncludeToken controls whether the real auth.token should be returned.
	// Only effective when NodeToken is provided and valid.
	IncludeToken bool `json:"include_token,omitempty"`
}

// QuickConfigFetchResp is the response for POST /api/config/fetch.
type QuickConfigFetchResp struct {
	Changes []string `json:"changes,omitempty"`
	// Format is the format of the returned content ("toml" or "json").
	Format string `json:"format"`
	// Content is the raw configuration content string.
	Content string `json:"content"`
	// ConfigJSON is the parsed common section configuration as a JSON object.
	ConfigJSON map[string]any `json:"config_json"`
	// Node contains basic information about the fetched node.
	Node QuickConfigNodeInfo `json:"node"`
}

// QuickConfigNodeInfo contains basic node information returned by the fetch endpoint.
type QuickConfigNodeInfo struct {
	ID     int    `json:"id"`
	Name   string `json:"name"`
	Tag    string `json:"tag"`
	Region string `json:"region"`
}

// QuickConfigApplyRequest is the request body for POST /api/config/apply.
// It applies a fetched common section configuration to the current frpc
// instance, preserving existing proxies and visitors.
type QuickConfigApplyRequest struct {
	// ConfigJSON is the common section configuration to apply, typically
	// obtained from a prior /api/config/fetch call.
	ConfigJSON map[string]any `json:"config_json"`
}

// QuickConfigApplyResp is the response for POST /api/config/apply.
type QuickConfigApplyResp struct {
	State configmgmt.QuickState `json:"state"`
	// Applied indicates whether the configuration was successfully applied.
	Applied bool `json:"applied"`
	// Warnings contains non-fatal issues encountered during the merge.
	Warnings []string `json:"warnings,omitempty"`
}
