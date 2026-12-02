// Copyright 2018 fatedier, fatedier@gmail.com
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
	"context"
	"fmt"
	"os"
	"os/signal"
	"strconv"
	"strings"
	"syscall"

	"github.com/spf13/cobra"

	"github.com/fatedier/frp/pkg/config"
	v1 "github.com/fatedier/frp/pkg/config/v1"
	"github.com/fatedier/frp/pkg/config/v1/validation"
	"github.com/fatedier/frp/pkg/policy/security"
	"github.com/fatedier/frp/pkg/util/log"
	"github.com/fatedier/frp/pkg/util/version"
	"github.com/fatedier/frp/server"
)

// reloadSignal is the signal that triggers a config reload. On POSIX
// systems this is SIGHUP; on Windows it is nil because SIGHUP is not
// available and reload must go through the HTTP admin API.
// reloadSignal is defined in signal_posix.go and signal_windows.go.

var (
	cfgFile          string
	showVersion      bool
	strictConfigMode bool
	allowUnsafe      []string

	serverCfg v1.ServerConfig
)

func init() {
	rootCmd.PersistentFlags().StringVarP(&cfgFile, "config", "c", "", "config file of frps")
	rootCmd.PersistentFlags().BoolVarP(&showVersion, "version", "v", false, "version of frps")
	rootCmd.PersistentFlags().BoolVarP(&strictConfigMode, "strict_config", "", true, "strict config parsing mode, unknown fields will cause errors")
	rootCmd.PersistentFlags().StringSliceVarP(&allowUnsafe, "allow-unsafe", "", []string{},
		fmt.Sprintf("allowed unsafe features, one or more of: %s", strings.Join(security.ServerUnsafeFeatures, ", ")))

	config.RegisterServerConfigFlags(rootCmd, &serverCfg)
}

var rootCmd = &cobra.Command{
	Use:   "frps",
	Short: "frps is the server of frp (https://github.com/fatedier/frp)",
	RunE: func(cmd *cobra.Command, args []string) error {
		if showVersion {
			fmt.Println(version.Full())
			return nil
		}

		if err := server.BeginConfigStartup(cfgFile); err != nil {
			return fmt.Errorf("prepare configuration startup: %w", err)
		}
		var (
			svrCfg         *v1.ServerConfig
			isLegacyFormat bool
			err            error
		)
		if cfgFile != "" {
			svrCfg, isLegacyFormat, err = config.LoadServerConfig(cfgFile, strictConfigMode)
			if err != nil {
				return failConfigStartup(err)
			}
			if isLegacyFormat {
				fmt.Printf("WARNING: ini format is deprecated and the support will be removed in the future, " +
					"please use yaml/json/toml format instead!\n")
			}
		} else {
			if err := serverCfg.Complete(); err != nil {
				fmt.Printf("failed to complete server config: %v\n", err)
				os.Exit(1)
			}
			svrCfg = &serverCfg
		}

		unsafeFeatures := security.NewUnsafeFeatures(allowUnsafe)
		validator := validation.NewConfigValidator(unsafeFeatures)
		warning, err := validator.ValidateServerConfig(svrCfg)
		if warning != nil {
			fmt.Printf("WARNING: %v\n", warning)
		}
		if err != nil {
			return failConfigStartup(err)
		}

		if err := runServer(svrCfg); err != nil {
			return failConfigStartup(err)
		}
		return nil
	},
}

func Execute() {
	rootCmd.SetGlobalNormalizationFunc(config.WordSepNormalizeFunc)
	if err := rootCmd.Execute(); err != nil {
		os.Exit(1)
	}
}

func failConfigStartup(cause error) error {
	fmt.Fprintf(os.Stderr, "frps startup failed: %v\n", cause)
	if err := server.RecoverConfigStartup(cfgFile); err != nil {
		return fmt.Errorf("configuration recovery failed: %w", err)
	}
	return cause
}

func runServer(cfg *v1.ServerConfig) (err error) {
	log.InitLogger(cfg.Log.To, cfg.Log.Level, int(cfg.Log.MaxDays), cfg.Log.DisablePrintColor)

	if cfgFile != "" {
		log.Infof("frps uses config file: %s", cfgFile)
	} else {
		log.Infof("frps uses command line arguments for config")
	}

	svr, err := server.NewService(cfg)
	if err != nil {
		return err
	}
	svr.SetConfigFilePath(cfgFile)

	// Write PID file if configured. The file is removed on graceful
	// shutdown so supervisors can detect a crashed process by the
	// stale PID file left behind.
	if cfg.PidFile != "" {
		if err := writePidFile(cfg.PidFile); err != nil {
			return fmt.Errorf("write pid file: %w", err)
		}
		log.Infof("frps wrote pid file: %s", cfg.PidFile)
	}

	if err := server.FinishConfigStartup(cfgFile); err != nil {
		log.Warnf("frps started but could not clear startup journal: %v", err)
	}

	// Start XFrp heartbeat reporter if enabled. The reporter runs in its
	// own goroutine and is tied to the service context so it stops when
	// frps shuts down.
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	if reporter := server.NewXFrpReporter(svr, svr, svr); reporter != nil {
		go reporter.Run(ctx)
	}

	// Handle SIGHUP (reload config), SIGINT/SIGTERM (graceful shutdown).
	// On Windows SIGHUP is unavailable and only SIGINT/SIGTERM fire; the
	// HTTP admin API (/api/v2/admin/reload) provides reload there.
	sigCh := make(chan os.Signal, 1)
	registerReloadSignal(sigCh) // adds SIGHUP on POSIX, no-op on Windows
	signal.Notify(sigCh, syscall.SIGINT, syscall.SIGTERM)
	go func() {
		for sig := range sigCh {
			if isReloadSignal(sig) {
				log.Infof("received %s signal, reloading config...", sig)
				state, reloadErr := svr.ReloadFromFile()
				if reloadErr != nil {
					log.Errorf("reload config failed: %v", reloadErr)
				} else {
					log.Infof("reload config success, warnings: %v", state.Warnings)
				}
				continue
			}
			switch sig {
			case syscall.SIGINT, syscall.SIGTERM:
				log.Infof("received %s signal, exiting...", sig)
				// Cancel the context so svr.Run returns and the
				// deferred cleanup (pid file removal) runs.
				cancel()
				return
			}
		}
	}()

	log.Infof("frps started successfully")
	svr.Run(ctx)
	// svr.Run returns when ctx is canceled; clean up PID file on exit.
	if cfg.PidFile != "" {
		_ = os.Remove(cfg.PidFile)
	}
	return
}

// writePidFile writes the current process ID to path. It refuses to
// overwrite the file only when it contains the PID of a process that is
// still running, to prevent two frps instances from clobbering each
// other's PID file. A PID file left behind by a crashed or killed
// process (stale) is detected and overwritten.
func writePidFile(path string) error {
	if existing, err := os.ReadFile(path); err == nil {
		if pidStr := strings.TrimSpace(string(existing)); pidStr != "" {
			if pid, perr := strconv.Atoi(pidStr); perr == nil {
				if pid == os.Getpid() {
					return nil // A POSIX re-exec keeps the same PID.
				}
				if pidAlive(pid) {
					return fmt.Errorf("pid file %s already exists and process %d appears to be running; remove it if frps is not running", path, pid)
				}
				log.Warnf("overwriting stale pid file %s: process %d is not running", path, pid)
			}
		}
	}
	return os.WriteFile(path, []byte(fmt.Sprintf("%d", os.Getpid())), 0o644)
}
