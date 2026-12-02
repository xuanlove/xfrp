package consts

import (
	"fmt"
	"time"

	"github.com/fatedier/frp/test/e2e/pkg/port"
)

const (
	TestString = "frp is a fast reverse proxy to help you expose a local server behind a NAT or firewall to the internet."

	DashboardUser       = "e2e-dashboard"
	DashboardPassword   = "e2e-dashboard-fixture"
	DashboardAuthConfig = "\nwebServer.user = \"" + DashboardUser +
		"\"\nwebServer.password = \"" + DashboardPassword + "\"\n"

	DefaultTimeout = 2 * time.Second
)

var (
	PortServerName  string
	PortClientAdmin string

	DefaultServerConfig = `
bindPort = {{ .%s }}
log.level = "trace"
`

	TrustedClientConfig = `
serverAddr = "127.0.0.1"
serverPort = {{ .%s }}
loginFailExit = false
log.level = "trace"
`
	DefaultClientConfig string

	LegacyDefaultServerConfig = `
	[common]
	bind_port = {{ .%s }}
	log_level = trace
	`

	LegacyTrustedClientConfig = `
	[common]
	server_addr = 127.0.0.1
	server_port = {{ .%s }}
	login_fail_exit = false
	log_level = trace
	`
	LegacyDefaultClientConfig string
)

func init() {
	PortServerName = port.GenName("Server")
	PortClientAdmin = port.GenName("ClientAdmin")
	LegacyDefaultServerConfig = fmt.Sprintf(LegacyDefaultServerConfig, port.GenName("Server"))
	LegacyTrustedClientConfig = fmt.Sprintf(LegacyTrustedClientConfig, PortServerName)
	LegacyDefaultClientConfig = LegacyTrustedClientConfig + "\ntls_insecure_skip_verify = true\n"

	DefaultServerConfig = fmt.Sprintf(DefaultServerConfig, port.GenName("Server"))
	TrustedClientConfig = fmt.Sprintf(TrustedClientConfig, PortServerName)
	DefaultClientConfig = TrustedClientConfig + "\ntransport.tls.insecureSkipVerify = true\n"
}
