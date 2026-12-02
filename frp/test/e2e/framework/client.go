package framework

import (
	"fmt"
	"net/http"
	"time"

	clientsdk "github.com/fatedier/frp/pkg/sdk/client"
	"github.com/fatedier/frp/test/e2e/framework/consts"
)

func (f *Framework) APIClientForFrpc(port int) *clientsdk.Client {
	client := clientsdk.New("127.0.0.1", port)
	client.SetAuth(consts.DashboardUser, consts.DashboardPassword)
	return client
}

func GetDashboard(port int, path string, timeout time.Duration) (*http.Response, error) {
	req, err := http.NewRequest(http.MethodGet, fmt.Sprintf("http://127.0.0.1:%d%s", port, path), nil)
	if err != nil {
		return nil, err
	}
	req.SetBasicAuth(consts.DashboardUser, consts.DashboardPassword)
	return (&http.Client{Timeout: timeout}).Do(req)
}
