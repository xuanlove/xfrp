package http

import (
	"testing"

	v1 "github.com/fatedier/frp/pkg/config/v1"
)

func TestQuickProfileSeparatesCredentials(t *testing.T) {
	current := &v1.ClientCommonConfig{ServerAddr: "a.invalid", ServerPort: 7000}
	current.Auth.Token = "only-a"
	current.WebServer.Password = "local"
	current.Transport.TLS.CertFile = "a.crt"
	current.Transport.TLS.KeyFile = "a.key"
	current.Transport.TLS.ServerName = "a.invalid"
	current.Transport.TLS.TrustedCaFile = "a-ca"
	current.Transport.TLS.InsecureSkipVerify = true
	if err := current.Complete(); err != nil {
		t.Fatal(err)
	}
	fields := map[string]any{"serverAddr": "b.invalid", "serverPort": 7000, "webServer": map[string]any{"password": "ignored"}}
	for _, v := range []any{nil, map[string]any{}, map[string]any{"token": "******"}, map[string]any{"token": "[PROTECTED]"}, map[string]any{"tokenSource": "unknown"}} {
		fields["auth"] = v
		if _, err := quickProfile(current, fields); err == nil {
			t.Fatal("switched without new credentials")
		}
	}
	fields["auth"] = map[string]any{"token": "only-b"}
	next, err := quickProfile(current, fields)
	if err != nil {
		t.Fatal(err)
	}
	if next.Auth.Token != "only-b" || next.WebServer.Password != "local" || next.Transport.TLS.InsecureSkipVerify ||
		next.Transport.TLS.TLSConfig != (v1.TLSConfig{}) || current.Auth.Token != "only-a" {
		t.Fatal("local configuration or credential boundary lost")
	}
	fields["serverAddr"] = "a.invalid"
	fields["auth"] = map[string]any{"token": "[PROTECTED]"}
	same, err := quickProfile(current, fields)
	if err != nil || same.Auth.Token != "only-a" {
		t.Fatal("same node did not retain credential")
	}
}
