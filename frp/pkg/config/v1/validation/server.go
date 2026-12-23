// Copyright 2023 The frp Authors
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

package validation

import (
	"fmt"
	"net"
	"slices"

	"github.com/samber/lo"

	v1 "github.com/fatedier/frp/pkg/config/v1"
)

func (v *ConfigValidator) ValidateServerConfig(c *v1.ServerConfig) (Warning, error) {
	var (
		warnings Warning
		errs     error
	)
	if !slices.Contains(SupportedAuthMethods, c.Auth.Method) {
		errs = AppendError(errs, fmt.Errorf("invalid auth method, optional values are %v", SupportedAuthMethods))
	}
	if !lo.Every(SupportedAuthAdditionalScopes, c.Auth.AdditionalScopes) {
		errs = AppendError(errs, fmt.Errorf("invalid auth additional scopes, optional values are %v", SupportedAuthAdditionalScopes))
	}

	errs = AppendError(errs, v.validateAuthTokenSource(c.Auth.Token, c.Auth.TokenSource))

	if err := validateLogConfig(&c.Log); err != nil {
		errs = AppendError(errs, err)
	}

	if err := validateWebServerConfig(&c.WebServer); err != nil {
		errs = AppendError(errs, err)
	}
	if err := validateMetricsServerConfig(&c.MetricsServer, &c.WebServer); err != nil {
		errs = AppendError(errs, err)
	}
	if c.Transport.TLS.UseSystemCa {
		errs = AppendError(errs, fmt.Errorf("transport.tls.useSystemCa is only supported in frpc transport.tls"))
	}

	if warning, err := validateAdminAPIConfig(c); err != nil {
		errs = AppendError(errs, err)
	} else if warning != nil && warnings == nil {
		warnings = warning
	}

	errs = AppendError(errs, ValidatePort(c.BindPort, "bindPort"))
	errs = AppendError(errs, ValidatePort(c.KCPBindPort, "kcpBindPort"))
	errs = AppendError(errs, ValidatePort(c.QUICBindPort, "quicBindPort"))
	errs = AppendError(errs, ValidatePort(c.VhostHTTPPort, "vhostHTTPPort"))
	errs = AppendError(errs, ValidatePort(c.VhostHTTPSPort, "vhostHTTPSPort"))
	errs = AppendError(errs, ValidatePort(c.TCPMuxHTTPConnectPort, "tcpMuxHTTPConnectPort"))
	if c.Transport.MaxPoolCount < 0 {
		errs = AppendError(errs, fmt.Errorf("invalid transport.maxPoolCount, must be non-negative"))
	}
	errs = AppendError(errs, validateListenerConflicts(c))

	for _, ports := range c.AllowPorts {
		if ports.Single > 0 {
			errs = AppendError(errs, ValidatePort(ports.Single, "allowPorts.single"))
		} else if ports.Start < 1 || ports.End < ports.Start || ports.End > 65535 {
			errs = AppendError(errs, fmt.Errorf("allowPorts range must satisfy 1 <= start <= end <= 65535"))
		}
	}

	for _, p := range c.HTTPPlugins {
		if !lo.Every(SupportedHTTPPluginOps, p.Ops) {
			errs = AppendError(errs, fmt.Errorf("invalid http plugin ops, optional values are %v", SupportedHTTPPluginOps))
		}
	}
	return warnings, errs
}

func validateListenerConflicts(c *v1.ServerConfig) error {
	type listener struct {
		name, network, address string
		port                   int
	}
	bindings := []listener{
		{"bindPort", "tcp", c.BindAddr, c.BindPort},
		{"kcpBindPort", "udp", c.BindAddr, c.KCPBindPort},
		{"quicBindPort", "udp", c.BindAddr, c.QUICBindPort},
		{"webServer.port", "tcp", c.WebServer.Addr, c.WebServer.Port},
		{"metricsServer.port", "tcp", c.MetricsServer.Addr, c.MetricsServer.Port},
		{"tcpMuxHTTPConnectPort", "tcp", c.ProxyBindAddr, c.TCPMuxHTTPConnectPort},
		{"sshTunnelGateway.bindPort", "tcp", c.BindAddr, c.SSHTunnelGateway.BindPort},
	}
	// frps intentionally multiplexes HTTP and HTTPS onto the control listener
	// when both its address and port are identical.
	if c.ProxyBindAddr != c.BindAddr || c.VhostHTTPPort != c.BindPort {
		bindings = append(bindings, listener{"vhostHTTPPort", "tcp", c.ProxyBindAddr, c.VhostHTTPPort})
	}
	if c.ProxyBindAddr != c.BindAddr || c.VhostHTTPSPort != c.BindPort {
		bindings = append(bindings, listener{"vhostHTTPSPort", "tcp", c.ProxyBindAddr, c.VhostHTTPSPort})
	}
	var errs error
	for i, binding := range bindings {
		for _, other := range bindings[:i] {
			// Web and metrics address sharing is checked by validateMetricsServerConfig.
			if binding.name == "metricsServer.port" && other.name == "webServer.port" {
				continue
			}
			if binding.port > 0 && binding.port == other.port && binding.network == other.network &&
				listenAddressesOverlap(binding.address, other.address) {
				errs = AppendError(errs, fmt.Errorf("%s and %s use the same %s listener port %d",
					binding.name, other.name, binding.network, binding.port))
			}
		}
	}
	return errs
}

func listenAddressesOverlap(a, b string) bool {
	if a == b || a == "" || b == "" || a == "::" || b == "::" {
		return true
	}
	ipA, ipB := net.ParseIP(a), net.ParseIP(b)
	if ipA != nil && ipB != nil && ipA.Equal(ipB) {
		return true
	}
	return (a == "0.0.0.0" && ipB != nil && ipB.To4() != nil) ||
		(b == "0.0.0.0" && ipA != nil && ipA.To4() != nil)
}

// validateAdminAPIConfig enforces that the admin API is securely
// configured when enabled. The admin endpoints expose remote config
// management, so they must be protected by a non-empty HMAC nodeToken
// and BasicAuth credentials. It also warns when the admin API is served
// over plain HTTP on a non-loopback address, because BasicAuth
// credentials and HMAC signatures would then travel in cleartext.
func validateAdminAPIConfig(c *v1.ServerConfig) (Warning, error) {
	if !c.AdminAPI.Enable {
		return nil, nil
	}

	var errs error
	if c.AdminAPI.NodeToken == "" {
		errs = AppendError(errs, fmt.Errorf("adminAPI.nodeToken must be set when adminAPI.enable is true (used for HMAC request signing)"))
	}
	if c.WebServer.User == "" {
		errs = AppendError(errs, fmt.Errorf("webServer.user must be set when adminAPI.enable is true (BasicAuth protects admin endpoints)"))
	}
	if c.WebServer.Password == "" {
		errs = AppendError(errs, fmt.Errorf("webServer.password must be set when adminAPI.enable is true (BasicAuth protects admin endpoints)"))
	}

	var warning Warning
	if c.WebServer.TLS == nil && !isLoopbackWebAddr(c.WebServer.Addr) {
		if c.AdminAPI.AllowInsecureHTTP {
			warning = fmt.Errorf("adminAPI permits cleartext HTTP on a non-loopback address")
		} else {
			errs = AppendError(errs, fmt.Errorf("adminAPI on a non-loopback address requires webServer.tls"))
		}
	}
	return warning, errs
}

// isLoopbackWebAddr reports whether the web server binds only to a
// loopback address (and is therefore not directly externally exposed).
// An empty address is treated as loopback because frp defaults it to
// 127.0.0.1 in WebServerConfig.Complete.
func isLoopbackWebAddr(addr string) bool {
	switch addr {
	case "", "127.0.0.1", "::1", "localhost":
		return true
	}
	return false
}
