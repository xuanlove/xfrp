// Copyright 2021 The frp Authors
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

package main

import (
	"fmt"
	"os"

	toml "github.com/pelletier/go-toml/v2"
	"github.com/spf13/cobra"

	"github.com/fatedier/frp/pkg/util/util"
)

func init() {
	var output, cert, key, dashboardCert, dashboardKey, dashboardBind string
	cmd := &cobra.Command{
		Use:   "prepare-upgrade",
		Short: "Stage an existing TOML configuration with updated TLS settings",
		Args:  cobra.NoArgs,
		RunE: func(_ *cobra.Command, _ []string) error {
			if cfgFile == "" || output == "" || cert == "" || key == "" {
				return fmt.Errorf("config, output, tls-cert and tls-key are required")
			}
			if (dashboardCert == "") != (dashboardKey == "") {
				return fmt.Errorf("dashboard certificate and key must be specified together")
			}
			data, err := os.ReadFile(cfgFile)
			if err != nil {
				return err
			}
			var values map[string]any
			if err := toml.Unmarshal(data, &values); err != nil {
				return fmt.Errorf("read existing TOML: %w", err)
			}
			tls := configSection(configSection(values, "transport"), "tls")
			tls["certFile"], tls["keyFile"], tls["force"] = cert, key, true
			if dashboardCert != "" || dashboardBind != "" {
				web := configSection(values, "webServer")
				if dashboardCert != "" {
					tls := configSection(web, "tls")
					tls["certFile"], tls["keyFile"] = dashboardCert, dashboardKey
				}
				if dashboardBind != "" {
					web["addr"] = dashboardBind
				}
			}
			data, err = toml.Marshal(values)
			if err != nil {
				return err
			}
			return util.AtomicWriteFile(output, data, 0o600)
		},
	}
	cmd.Flags().StringVar(&output, "output", "", "path for the staged TOML")
	cmd.Flags().StringVar(&cert, "tls-cert", "", "transport TLS certificate")
	cmd.Flags().StringVar(&key, "tls-key", "", "transport TLS private key")
	cmd.Flags().StringVar(&dashboardCert, "dashboard-cert", "", "Dashboard TLS certificate")
	cmd.Flags().StringVar(&dashboardKey, "dashboard-key", "", "Dashboard TLS private key")
	cmd.Flags().StringVar(&dashboardBind, "dashboard-bind", "", "Dashboard listen address")
	rootCmd.AddCommand(cmd)
}

func configSection(values map[string]any, key string) map[string]any {
	if section, ok := values[key].(map[string]any); ok {
		return section
	}
	section := make(map[string]any)
	values[key] = section
	return section
}
