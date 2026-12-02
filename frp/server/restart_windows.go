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

//go:build windows

package server

import (
	"fmt"
	"os"
	"os/exec"
)

// restartProcess spawns a successor frps process with the same arguments and
// environment, then exits the current process. Windows has no atomic
// syscall.Exec, so the new process is started as a child; the PID file will
// be rewritten by the successor when it starts.
func restartProcess() error {
	exe, err := os.Executable()
	if err != nil {
		return err
	}

	cmd := exec.Command(exe, os.Args[1:]...)
	cmd.Stdout = os.Stdout
	cmd.Stderr = os.Stderr
	cmd.Stdin = os.Stdin
	cmd.Env = append(os.Environ(), fmt.Sprintf("XFRP_RESTART_PARENT_PID=%d", os.Getpid()))
	if err := cmd.Start(); err != nil {
		return err
	}

	// Exit the parent after the successor has been spawned. The deferred
	// PID-file cleanup in runServer will not run on os.Exit, so the new
	// process will overwrite the stale PID file on startup.
	os.Exit(0)
	return nil
}
