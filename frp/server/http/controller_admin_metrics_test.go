package http

import "testing"

func TestMaskIndependentMetricsCredentials(t *testing.T) {
	metrics := map[string]any{"user": "monitor", "password": "fixture"}
	cfg := map[string]any{"metricsServer": metrics}
	maskConfig(cfg)
	if metrics["password"] != maskedValue || metrics["user"] != "monitor" {
		t.Fatal("metrics password must be masked even without a dashboard")
	}
}
