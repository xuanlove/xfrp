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
	"io"
	"net/http"
	"strings"
	"time"

	"github.com/fatedier/frp/client/configmgmt"
	"github.com/fatedier/frp/client/http/model"
	v1 "github.com/fatedier/frp/pkg/config/v1"
	httppkg "github.com/fatedier/frp/pkg/util/http"
	"github.com/fatedier/frp/pkg/util/jsonx"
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
	ctx.Resp.Header().Set("Cache-Control", "no-store")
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

	httpReq, err := http.NewRequestWithContext(ctx.Req.Context(), http.MethodGet, fetchURL, nil)
	if err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, fmt.Sprintf("build request error: %v", err))
	}
	if req.NodeToken != "" {
		httpReq.Header.Set("X-Node-Token", req.NodeToken)
	}

	httpClient := &http.Client{
		Timeout: 15 * time.Second,
		// Never forward X-Node-Token to a redirected endpoint.
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}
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
			fmt.Sprintf("XFrp backend returned HTTP %d", resp.StatusCode))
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

	if data.Node.ID != req.NodeID {
		return nil, httppkg.NewError(http.StatusBadGateway, "返回的节点与请求不一致")
	}
	var changes []string
	if current := c.manager.GetCommonConfig(); current != nil {
		if next, err := quickProfile(current, data.ConfigJSON); err == nil {
			changes = configmgmt.ChangedFields(current, next)
		}
	}
	return model.QuickConfigFetchResp{
		Changes:    changes,
		Format:     data.Format,
		Content:    data.Content,
		ConfigJSON: data.ConfigJSON,
		Node:       data.Node,
	}, nil
}

// Only connection settings can enter a trial. Keep local management, log,
// store and proxy sources outside the downloaded profile.
func quickProfile(current *v1.ClientCommonConfig, fields map[string]any) (*v1.ClientCommonConfig, error) {
	var profile struct {
		ServerAddr string
		ServerPort int
		Auth       struct {
			Method string
			Token  *string
		}
		Transport struct {
			Protocol string
			TCPMux   *bool
			TLS      struct {
				Enable                    *bool
				UseSystemCa               *bool
				TrustedCaFile, ServerName *string
			}
		}
	}
	raw, err := json.Marshal(fields)
	if err != nil || json.Unmarshal(raw, &profile) != nil || current == nil || strings.TrimSpace(profile.ServerAddr) == "" || profile.ServerPort < 1 || profile.ServerPort > 65535 {
		return nil, errors.New("节点地址或端口无效")
	}
	next := *current
	next.ServerAddr, next.ServerPort = profile.ServerAddr, profile.ServerPort
	switching := next.ServerAddr != current.ServerAddr || next.ServerPort != current.ServerPort
	if profile.Auth.Method != "" && profile.Auth.Method != "token" {
		return nil, errors.New("仅支持 Token 认证的快速试连")
	}
	token := profile.Auth.Token
	if token != nil && configmgmt.MaskedToken(*token) {
		token = nil
	}
	if switching {
		if token == nil {
			return nil, errors.New("跨节点试连需要目标节点的真实凭据，请重新拉取")
		}
		next.Auth = v1.AuthClientConfig{Method: "token", AdditionalScopes: current.Auth.AdditionalScopes}
		next.Transport.TLS.TLSConfig = v1.TLSConfig{}
		next.Transport.TLS.InsecureSkipVerify = false
	}
	if token != nil {
		next.Auth.Method = "token"
		next.Auth.TokenSource = nil
		next.Auth.Token = *token
	}
	if v := profile.Transport.Protocol; v != "" {
		next.Transport.Protocol = v
	}
	if v := profile.Transport.TCPMux; v != nil {
		next.Transport.TCPMux = v
	}
	tls := profile.Transport.TLS
	if tls.Enable != nil {
		next.Transport.TLS.Enable = tls.Enable
	}
	if tls.UseSystemCa != nil {
		next.Transport.TLS.UseSystemCa = *tls.UseSystemCa
	}
	if tls.TrustedCaFile != nil {
		next.Transport.TLS.TrustedCaFile = *tls.TrustedCaFile
	}
	if tls.ServerName != nil {
		next.Transport.TLS.ServerName = *tls.ServerName
	}
	if err := next.Complete(); err != nil {
		return nil, errors.New("连接参数不完整")
	}
	return &next, nil
}

func (c *Controller) ApplyQuickConfig(ctx *httppkg.Context) (any, error) {
	ctx.Resp.Header().Set("Cache-Control", "no-store")
	body, err := ctx.Body()
	var req model.QuickConfigApplyRequest
	if err != nil || json.Unmarshal(body, &req) != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, "试连请求无效")
	}
	current := c.manager.GetCommonConfig()
	next, err := quickProfile(current, req.ConfigJSON)
	if err != nil {
		return nil, httppkg.NewError(http.StatusBadRequest, err.Error())
	}
	state, err := c.manager.TrialQuickConfig(current, next)
	if err != nil {
		return nil, httppkg.NewError(http.StatusBadGateway, "试连失败，请检查目标地址、认证凭据与 TLS 设置")
	}
	return model.QuickConfigApplyResp{Applied: true, State: state}, nil
}

func (c *Controller) QuickState(ctx *httppkg.Context) (any, error) {
	ctx.Resp.Header().Set("Cache-Control", "no-store")
	return c.manager.QuickConfigState(), nil
}

func (c *Controller) SaveQuickConfig(ctx *httppkg.Context) (any, error) {
	return c.confirmQuick(ctx, false)
}

func (c *Controller) RestoreQuickConfig(ctx *httppkg.Context) (any, error) {
	return c.confirmQuick(ctx, true)
}

func (c *Controller) confirmQuick(ctx *httppkg.Context, restore bool) (any, error) {
	ctx.Resp.Header().Set("Cache-Control", "no-store")
	body, err := ctx.Body()
	var req struct {
		ID string `json:"id"`
	}
	if err != nil || json.Unmarshal(body, &req) != nil || req.ID == "" {
		return nil, httppkg.NewError(http.StatusBadRequest, "缺少确认标识")
	}
	state, err := c.manager.ConfirmQuickConfig(req.ID, restore)
	if err != nil {
		return nil, c.toHTTPError(err)
	}
	return state, nil
}
