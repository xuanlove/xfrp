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
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strings"
	"time"

	v1 "github.com/fatedier/frp/pkg/config/v1"
	httppkg "github.com/fatedier/frp/pkg/util/http"
	"github.com/fatedier/frp/pkg/util/jsonx"

	"github.com/fatedier/frp/client/http/model"
)

// xfrpAPIResponse is the envelope returned by the XFrp management backend's
// /api/nodes/:id/frpc-config endpoint.
type xfrpAPIResponse struct {
	Code int             `json:"code"`
	Msg  string          `json:"msg"`
	Data json.RawMessage `json:"data"`
}

// xfrpFrpcConfigData is the data payload of the XFrp frpc-config endpoint.
type xfrpFrpcConfigData struct {
	Format     string                    `json:"format"`
	Content    string                    `json:"content"`
	ConfigJSON map[string]any            `json:"config_json"`
	Node       model.QuickConfigNodeInfo `json:"node"`
}

// FetchQuickConfig handles POST /api/config/fetch.
// It contacts an XFrp management backend to pull the common section
// configuration for a specific node, returning it to the caller without
// applying it. Use ApplyQuickConfig to apply the fetched configuration.
func (c *Controller) FetchQuickConfig(ctx *httppkg.Context) (any, error) {
	body, err := ctx.Body()
	if err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, fmt.Sprintf("read request body error: %v", err))
	}

	var req model.QuickConfigFetchRequest
	if err := jsonx.Unmarshal(body, &req); err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, fmt.Sprintf("parse JSON error: %v", err))
	}

	if req.APIBaseURL == "" {
		return nil, httppkg.NewError(http.StatusBadRequest, "api_base_url is required")
	}
	if req.NodeID <= 0 {
		return nil, httppkg.NewError(http.StatusBadRequest, "node_id must be positive")
	}

	// Build request URL. The XFrp API path is /api/nodes/:id/frpc-config.
	apiURL := strings.TrimRight(req.APIBaseURL, "/")
	// If the base URL doesn't already end with /api, append it.
	if !strings.HasSuffix(apiURL, "/api") {
		apiURL += "/api"
	}
	fetchURL := fmt.Sprintf("%s/nodes/%d/frpc-config?format=json", apiURL, req.NodeID)
	if req.IncludeToken {
		fetchURL += "&include_token=true"
	}

	httpReq, err := http.NewRequestWithContext(context.Background(), http.MethodGet, fetchURL, nil)
	if err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, fmt.Sprintf("build request error: %v", err))
	}
	if req.NodeToken != "" {
		httpReq.Header.Set("X-Node-Token", req.NodeToken)
	}

	httpClient := &http.Client{Timeout: 15 * time.Second}
	resp, err := httpClient.Do(httpReq)
	if err != nil {
		return nil, httppkg.NewError(http.StatusBadGateway, fmt.Sprintf("fetch config from XFrp backend error: %v", err))
	}
	defer resp.Body.Close()

	// Limit the response body to 10MB to bound memory use when reading
	// from the external XFrp management backend.
	respBody, err := io.ReadAll(io.LimitReader(resp.Body, 10<<20))
	if err != nil {
		return nil, httppkg.NewError(http.StatusBadGateway, fmt.Sprintf("read XFrp response error: %v", err))
	}

	if resp.StatusCode != http.StatusOK {
		return nil, httppkg.NewError(http.StatusBadGateway,
			fmt.Sprintf("XFrp backend returned HTTP %d: %s", resp.StatusCode, string(respBody)))
	}

	var apiResp xfrpAPIResponse
	if err := jsonx.Unmarshal(respBody, &apiResp); err != nil {
		return nil, httppkg.NewError(http.StatusBadGateway, fmt.Sprintf("parse XFrp response error: %v", err))
	}

	if apiResp.Code != 0 {
		return nil, httppkg.NewError(http.StatusBadGateway,
			fmt.Sprintf("XFrp backend error: %s", apiResp.Msg))
	}

	var data xfrpFrpcConfigData
	if err := jsonx.Unmarshal(apiResp.Data, &data); err != nil {
		return nil, httppkg.NewError(http.StatusBadGateway, fmt.Sprintf("parse XFrp config data error: %v", err))
	}

	return model.QuickConfigFetchResp{
		Format:     data.Format,
		Content:    data.Content,
		ConfigJSON: data.ConfigJSON,
		Node:       data.Node,
	}, nil
}

// ApplyQuickConfig handles POST /api/config/apply.
// It takes a previously fetched common section configuration (as JSON),
// merges it into the current frpc configuration by replacing only the
// common section (proxies and visitors are preserved), and triggers a
// reload so the new configuration takes effect immediately.
func (c *Controller) ApplyQuickConfig(ctx *httppkg.Context) (any, error) {
	body, err := ctx.Body()
	if err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, fmt.Sprintf("read request body error: %v", err))
	}

	var req model.QuickConfigApplyRequest
	if err := jsonx.Unmarshal(body, &req); err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, fmt.Sprintf("parse JSON error: %v", err))
	}

	if len(req.ConfigJSON) == 0 {
		return nil, httppkg.NewError(http.StatusBadRequest, "config_json is required")
	}

	// Serialize the config_json back to JSON bytes for decoding.
	jsonBytes, err := json.Marshal(req.ConfigJSON)
	if err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, fmt.Sprintf("marshal config_json error: %v", err))
	}

	// Start from the current settings so a downloaded connection profile
	// cannot reset the management server or other omitted common settings.
	common := &v1.ClientCommonConfig{}
	current := c.manager.GetCommonConfig()
	if current != nil {
		baseline, err := json.Marshal(current)
		if err != nil || json.Unmarshal(baseline, common) != nil {
			return nil, httppkg.NewError(http.StatusInternalServerError, "copy current common configuration failed")
		}
	}
	if incoming, ok := req.ConfigJSON["auth"].(map[string]any); ok {
		if token, exists := incoming["token"]; exists && token != "[PROTECTED]" {
			common.Auth.TokenSource = nil
		}
	}
	if err := jsonx.UnmarshalWithOptions(jsonBytes, common, jsonx.DecodeOptions{
		RejectUnknownMembers: false,
	}); err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, fmt.Sprintf("parse common config error: %v", err))
	}

	if current != nil && (current.ServerAddr != common.ServerAddr || current.ServerPort != common.ServerPort) {
		if _, supplied := req.ConfigJSON["auth"]; !supplied {
			return nil, httppkg.NewError(http.StatusBadRequest, "auth configuration is required when switching nodes")
		}
	}

	// Complete fills in defaults for omitted fields.
	if err := common.Complete(); err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, fmt.Sprintf("complete common config error: %v", err))
	}

	// Merge: use the fetched common config as the new common section.
	// ProxyConfigurer and VisitorConfigurer are preserved by ApplyCommonConfig.
	if err := c.manager.ApplyCommonConfig(common); err != nil {
		return nil, c.toHTTPError(err)
	}

	return model.QuickConfigApplyResp{
		Applied: true,
	}, nil
}
