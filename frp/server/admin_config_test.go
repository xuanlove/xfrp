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

package server

import (
	"errors"
	"os"
	"path/filepath"
	"reflect"
	"sync"

	"github.com/fatedier/frp/server/http/model"
	"testing"
)

// TestDeepMergeMap is the protection matrix for config merges pushed from
// the management backend: masked placeholders and empty protected values
// must never overwrite installation-specific secrets, while regular fields
// must merge (recursively) as expected.
func TestDeepMergeMap(t *testing.T) {
	tests := []struct {
		name string
		dst  map[string]any
		src  map[string]any
		want map[string]any
	}{
		{
			name: "masked auth.token skipped",
			dst:  map[string]any{"auth": map[string]any{"token": "real-secret"}},
			src:  map[string]any{"auth": map[string]any{"token": maskedValue}},
			want: map[string]any{"auth": map[string]any{"token": "real-secret"}},
		},
		{
			name: "masked adminAPI.nodeToken skipped",
			dst:  map[string]any{"adminAPI": map[string]any{"nodeToken": "admin-secret"}},
			src:  map[string]any{"adminAPI": map[string]any{"nodeToken": maskedValue}},
			want: map[string]any{"adminAPI": map[string]any{"nodeToken": "admin-secret"}},
		},
		{
			name: "masked xfrpReport.nodeToken skipped",
			dst:  map[string]any{"xfrpReport": map[string]any{"nodeToken": "node-secret"}},
			src:  map[string]any{"xfrpReport": map[string]any{"nodeToken": maskedValue}},
			want: map[string]any{"xfrpReport": map[string]any{"nodeToken": "node-secret"}},
		},
		{
			name: "masked webServer.password skipped",
			dst:  map[string]any{"webServer": map[string]any{"password": "pass"}},
			src:  map[string]any{"webServer": map[string]any{"password": maskedValue}},
			want: map[string]any{"webServer": map[string]any{"password": "pass"}},
		},
		{
			name: "empty protected auth.token skipped",
			dst:  map[string]any{"auth": map[string]any{"token": "real-secret"}},
			src:  map[string]any{"auth": map[string]any{"token": ""}},
			want: map[string]any{"auth": map[string]any{"token": "real-secret"}},
		},
		{
			name: "empty protected webServer.password skipped",
			dst:  map[string]any{"webServer": map[string]any{"password": "pass", "user": "admin"}},
			src:  map[string]any{"webServer": map[string]any{"password": ""}},
			want: map[string]any{"webServer": map[string]any{"password": "pass", "user": "admin"}},
		},
		{
			name: "empty protected adminAPI.nodeToken skipped",
			// 文件层保护：内存 ApplyConfig 会保留该字段，但若空值落盘，
			// 重启后从文件加载将静默禁用 admin API
			dst:  map[string]any{"adminAPI": map[string]any{"nodeToken": "admin-secret"}},
			src:  map[string]any{"adminAPI": map[string]any{"nodeToken": ""}},
			want: map[string]any{"adminAPI": map[string]any{"nodeToken": "admin-secret"}},
		},
		{
			name: "empty protected xfrpReport.nodeToken skipped",
			dst:  map[string]any{"xfrpReport": map[string]any{"nodeToken": "node-secret"}},
			src:  map[string]any{"xfrpReport": map[string]any{"nodeToken": ""}},
			want: map[string]any{"xfrpReport": map[string]any{"nodeToken": "node-secret"}},
		},
		{
			name: "empty non-protected field clears value",
			dst:  map[string]any{"subDomainHost": "xfrp.example.com"},
			src:  map[string]any{"subDomainHost": ""},
			want: map[string]any{"subDomainHost": ""},
		},
		{
			name: "masked value on non-protected key is applied",
			// Only the four protected keys get mask protection; elsewhere the
			// literal string is legitimate data.
			dst:  map[string]any{"note": "old"},
			src:  map[string]any{"note": maskedValue},
			want: map[string]any{"note": maskedValue},
		},
		{
			name: "normal fields override",
			dst:  map[string]any{"vhostHTTPPort": 8080, "maxPoolCount": 5},
			src:  map[string]any{"vhostHTTPPort": 8081},
			want: map[string]any{"vhostHTTPPort": 8081, "maxPoolCount": 5},
		},
		{
			name: "nested maps merge recursively",
			dst:  map[string]any{"transport": map[string]any{"tcpMux": true, "heartbeatTimeout": 90}},
			src:  map[string]any{"transport": map[string]any{"heartbeatTimeout": -1}},
			want: map[string]any{"transport": map[string]any{"tcpMux": true, "heartbeatTimeout": -1}},
		},
		{
			name: "map replaces scalar",
			dst:  map[string]any{"transport": "oops"},
			src:  map[string]any{"transport": map[string]any{"tcpMux": true}},
			want: map[string]any{"transport": map[string]any{"tcpMux": true}},
		},
		{
			name: "scalar replaces map",
			dst:  map[string]any{"transport": map[string]any{"tcpMux": true}},
			src:  map[string]any{"transport": "scalar"},
			want: map[string]any{"transport": "scalar"},
		},
		{
			name: "deeply nested protected path skipped",
			dst: map[string]any{
				"xfrpReport": map[string]any{
					"nodeToken": "secret",
					"extra":     map[string]any{"keep": 1},
				},
			},
			src: map[string]any{
				"xfrpReport": map[string]any{
					"nodeToken": maskedValue,
					"extra":     map[string]any{"keep": 2},
				},
			},
			want: map[string]any{
				"xfrpReport": map[string]any{
					"nodeToken": "secret",
					"extra":     map[string]any{"keep": 2},
				},
			},
		},
		{
			name: "installer transport TLS survives a legacy config pull",
			dst:  map[string]any{"transport": map[string]any{"tls": map[string]any{"force": true, "certFile": "server.pem", "keyFile": "server.key"}}},
			src:  map[string]any{"transport": map[string]any{"tls": map[string]any{"force": false, "certFile": nil, "keyFile": ""}}},
			want: map[string]any{"transport": map[string]any{"tls": map[string]any{"force": true, "certFile": "server.pem", "keyFile": "server.key"}}},
		},
		{
			name: "src-only keys added",
			dst:  map[string]any{"a": 1},
			src:  map[string]any{"b": 2},
			want: map[string]any{"a": 1, "b": 2},
		},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			got := deepMergeMap(tt.dst, tt.src)
			if !reflect.DeepEqual(got, tt.want) {
				t.Fatalf("deepMergeMap() = %#v, want %#v", got, tt.want)
			}
		})
	}
}

// A masked value for a protected key must be skipped even when the dst has
// no matching section yet (nothing to protect, but the mask must still not
// be persisted as the real value).
func TestDeepMergeMapMaskedIntoEmptyDst(t *testing.T) {
	got := deepMergeMap(map[string]any{}, map[string]any{
		"auth": map[string]any{"token": maskedValue},
	})
	want := map[string]any{}
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("got %#v, want %#v", got, want)
	}
}

// protectedEmptyKeys and protectedMaskKeys must stay in sync with the
// fields masked by maskConfig in server/http — a drift would silently
// remove protection for one side of the pair. The masked fields must be
// covered by BOTH lists (empty-value protection and mask protection);
// protectedEmptyKeys may additionally contain non-masked installation
// fields (webServer.addr/user/token).
func TestProtectedKeySetsCoverMaskedFields(t *testing.T) {
	maskedFields := []string{
		"auth.token",
		"adminAPI.nodeToken",
		"xfrpReport.nodeToken",
		"webServer.password",
		"metricsServer.password",
		"webServer.token",
	}
	for _, f := range maskedFields {
		if !protectedMaskKeys[f] {
			t.Errorf("protectedMaskKeys is missing %q (mask protection drift)", f)
		}
		if !protectedEmptyKeys[f] {
			t.Errorf("protectedEmptyKeys is missing %q (empty-value protection drift)", f)
		}
	}
}

func TestCommitConfigKeepsDurableAndAppliedRevisionsTogether(t *testing.T) {
	path := filepath.Join(t.TempDir(), "frps.toml")
	if err := os.WriteFile(path, []byte("bindPort = 7000\nxfrpConfigVersion = 1\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	startup, _, err := decodeServerConfig(map[string]any{"bindPort": 7000, "xfrpConfigVersion": 1})
	if err != nil {
		t.Fatal(err)
	}
	svr := &Service{cfg: &startup, configFilePath: path}

	pending, err := svr.CommitConfig(map[string]any{"vhostHTTPPort": float64(8080)}, 2)
	if err != nil || !pending.RestartRequired || pending.PersistedVersion != 2 || pending.AppliedVersion != 1 ||
		pending.Config.VhostHTTPPort != 0 {
		t.Fatalf("unexpected pending state: %+v, %v", pending, err)
	}
	retry, err := svr.CommitConfig(map[string]any{"vhostHTTPPort": float64(8080)}, 2)
	if err != nil || !reflect.DeepEqual(retry, pending) {
		t.Fatalf("idempotent retry returned %+v, %v", retry, err)
	}
	for _, revision := range []int64{1, 2} {
		if _, err := svr.CommitConfig(map[string]any{"vhostHTTPPort": 8081}, revision); !errors.Is(err, model.ErrConfigRevisionConflict) {
			t.Fatalf("revision %d: expected conflict, got %v", revision, err)
		}
	}
	if _, err := svr.CommitConfig(map[string]any{"vhostHTTPPort": -1}, 3); err == nil {
		t.Fatal("accepted invalid port")
	}
	if got := svr.ConfigSnapshot(); !reflect.DeepEqual(got, pending) {
		t.Fatalf("failed write changed snapshot: %+v", got)
	}

	// Two writers can race, but only one content value can claim a revision.
	var results [2]error
	var wg sync.WaitGroup
	for i, host := range []string{"one.example.test", "two.example.test"} {
		wg.Go(func() {
			state, err := svr.CommitConfig(map[string]any{"subDomainHost": host, "vhostHTTPPort": nil}, 3)
			results[i] = err
			if err == nil && (state.PersistedVersion != 3 || state.AppliedVersion != 3 || state.RestartRequired || state.Config.SubDomainHost != host) {
				t.Errorf("unexpected commit result: %+v", state)
			}
		})
	}
	wg.Wait()
	switch {
	case results[0] == nil && errors.Is(results[1], model.ErrConfigRevisionConflict):
	case results[1] == nil && errors.Is(results[0], model.ErrConfigRevisionConflict):
	default:
		t.Fatalf("expected one accepted commit and one conflict: %v", results)
	}
}

func TestRemoteCommitPreservesConfigurationTemplate(t *testing.T) {
	path := filepath.Join(t.TempDir(), "frps.toml")
	original := []byte("bindPort = 7000\nlog.level = \"{{print \"info\"}}\"\nxfrpConfigVersion = 1\n")
	if err := os.WriteFile(path, original, 0o600); err != nil {
		t.Fatal(err)
	}
	cfg, _, err := decodeServerConfig(map[string]any{"bindPort": 7000, "xfrpConfigVersion": 1})
	if err != nil {
		t.Fatal(err)
	}
	svr := &Service{cfg: &cfg}
	svr.SetConfigFilePath(path)
	if _, err := svr.CommitConfig(map[string]any{"maxPortsPerClient": 3}, 2); err == nil {
		t.Fatal("writing a rendered configuration should require a local template edit")
	}
	retained, err := os.ReadFile(path)
	if err != nil || string(retained) != string(original) {
		t.Fatalf("template source changed: %q, %v", retained, err)
	}
}

func TestMetricsServerChangesRequireRestart(t *testing.T) {
	start, _, err := decodeServerConfig(map[string]any{"bindPort": 7000, "metricsServer": map[string]any{"port": 7620, "password": "initial"}})
	if err != nil {
		t.Fatal(err)
	}
	svr := &Service{cfg: &start}
	next := start
	next.MetricsServer.Port = 7621
	next.MetricsServer.Password = "updated"
	state := svr.prepareConfig(next, nil)
	if !state.RestartRequired || state.Config.MetricsServer.Port != 7620 || state.Config.MetricsServer.Password != "initial" {
		t.Fatal("changes to the metrics listener must wait for restart")
	}
	if _, _, err = decodeServerConfig(map[string]any{"bindPort": 7000, "metricsServer": map[string]any{"port": 7000}}); err == nil {
		t.Fatal("expected conflict with the control listener")
	}
}

func TestServerConfigRejectsPortConflictBeforeReplacingFile(t *testing.T) {
	_, _, err := decodeServerConfig(map[string]any{
		"bindPort": 7000, "vhostHTTPPort": 7500,
		"webServer": map[string]any{"addr": "127.0.0.1", "port": 7500},
	})
	if err == nil {
		t.Fatal("expected Dashboard and HTTP vhost listener overlap")
	}

	if _, _, err := decodeServerConfig(map[string]any{"bindPort": 7000, "vhostHTTPPort": 7000}); err != nil {
		t.Fatalf("the frp control listener supports HTTP multiplexing: %v", err)
	}
}
