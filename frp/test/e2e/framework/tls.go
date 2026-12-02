package framework

import (
	"crypto/tls"

	"github.com/fatedier/frp/pkg/transport"
	"github.com/fatedier/frp/test/e2e/pkg/cert"
)

// LocalTLSFiles writes a certificate valid for loopback and its CA into this fixture.
func (f *Framework) LocalTLSFiles() (certPath, keyPath, caPath string) {
	artifacts, err := (&cert.SelfSignedCertGenerator{}).Generate("127.0.0.1")
	ExpectNoError(err)
	return f.WriteTempFile("origin.crt", string(artifacts.Cert)),
		f.WriteTempFile("origin.key", string(artifacts.Key)),
		f.WriteTempFile("origin-ca.crt", string(artifacts.CACert))
}

// LocalHTTPSOrigin provides a loopback certificate and the CA trusted by its client.
func (f *Framework) LocalHTTPSOrigin() (*tls.Config, string) {
	certPath, keyPath, caPath := f.LocalTLSFiles()
	config, err := transport.NewServerTLSConfig(certPath, keyPath, "")
	ExpectNoError(err)
	return config, caPath
}
