package framework

import (
	"crypto/tls"

	"github.com/fatedier/frp/pkg/transport"
	"github.com/fatedier/frp/test/e2e/pkg/cert"
)

// LocalHTTPSOrigin provides a loopback certificate and the CA trusted by its client.
func (f *Framework) LocalHTTPSOrigin() (*tls.Config, string) {
	artifacts, err := (&cert.SelfSignedCertGenerator{}).Generate("127.0.0.1")
	ExpectNoError(err)
	certPath := f.WriteTempFile("origin.crt", string(artifacts.Cert))
	keyPath := f.WriteTempFile("origin.key", string(artifacts.Key))
	caPath := f.WriteTempFile("origin-ca.crt", string(artifacts.CACert))
	config, err := transport.NewServerTLSConfig(certPath, keyPath, "")
	ExpectNoError(err)
	return config, caPath
}
