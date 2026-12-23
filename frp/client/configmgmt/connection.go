package configmgmt

import (
	"sort"
	"strings"

	v1 "github.com/fatedier/frp/pkg/config/v1"
)

func MaskedToken(t string) bool {
	t = strings.TrimSpace(t)
	return strings.EqualFold(t, "[PROTECTED]") || (len(t) > 0 && strings.Trim(t, "*•") == "")
}

// ConnectionFields is the complete allowlist for persistent scalar edits.
// Callers must only expose the keys, never the values, in summaries.
func ConnectionFields(c *v1.ClientCommonConfig) map[string]any {
	t := c.Transport
	return map[string]any{
		"serverAddr": c.ServerAddr, "serverPort": c.ServerPort,
		"auth.method": string(c.Auth.Method), "auth.token": c.Auth.Token,
		"transport.protocol": t.Protocol, "transport.tcpMux": *t.TCPMux,
		"transport.tls.useSystemCa":        t.TLS.UseSystemCa,
		"transport.tls.insecureSkipVerify": t.TLS.InsecureSkipVerify, "transport.tls.enable": *t.TLS.Enable, "transport.tls.trustedCaFile": t.TLS.TrustedCaFile,
		"transport.tls.serverName": t.TLS.ServerName, "transport.tls.certFile": t.TLS.CertFile,
		"transport.tls.keyFile": t.TLS.KeyFile,
	}
}

func ChangedFields(from, to *v1.ClientCommonConfig) []string {
	var keys []string
	prev := ConnectionFields(from)
	for key, v := range ConnectionFields(to) {
		if prev[key] != v {
			keys = append(keys, key)
		}
	}
	sort.Strings(keys)
	return keys
}
