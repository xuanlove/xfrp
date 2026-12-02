package features

import (
	"fmt"
	"time"

	"github.com/onsi/ginkgo/v2"

	"github.com/fatedier/frp/test/e2e/framework"
)

var _ = ginkgo.Describe("[Feature: Heartbeat]", func() {
	f := framework.NewDefaultFramework()

	ginkgo.It("disable application layer heartbeat", func() {
		certPath, keyPath, caPath := f.LocalTLSFiles()
		serverPort := f.AllocPort()
		serverConf := fmt.Sprintf(`
		bindAddr = "0.0.0.0"
		bindPort = %d
		transport.tls.certFile = "%s"
		transport.tls.keyFile = "%s"
		transport.heartbeatTimeout = -1
		transport.tcpMuxKeepaliveInterval = 2
		`, serverPort, certPath, keyPath)

		remotePort := f.AllocPort()
		clientConf := fmt.Sprintf(`
		serverAddr = "127.0.0.1"
		serverPort = %d
		transport.tls.trustedCaFile = "%s"
		log.level = "trace"
		transport.heartbeatInterval = -1
		transport.heartbeatTimeout = -1
		transport.tcpMuxKeepaliveInterval = 2

		[[proxies]]
		name = "tcp"
		type = "tcp"
		localPort = %d
		remotePort = %d
		`, serverPort, caPath, f.PortByName(framework.TCPEchoServerPort), remotePort)

		// run frps and frpc
		f.RunProcesses(serverConf, []string{clientConf})

		framework.NewRequestExpect(f).Protocol("tcp").Port(remotePort).Ensure()

		time.Sleep(5 * time.Second)
		framework.NewRequestExpect(f).Protocol("tcp").Port(remotePort).Ensure()
	})
})
