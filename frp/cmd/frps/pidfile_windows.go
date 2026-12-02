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

package main

import (
	"errors"
	"fmt"
	"os"
	"strconv"

	"golang.org/x/sys/windows"
)

func waitForRestartParent() error {
	value := os.Getenv("XFRP_RESTART_PARENT_PID")
	if value == "" {
		return nil
	}
	_ = os.Unsetenv("XFRP_RESTART_PARENT_PID")
	pid, err := strconv.ParseUint(value, 10, 32)
	if err != nil || pid == 0 {
		return fmt.Errorf("invalid frps restart parent PID")
	}
	parent, err := windows.OpenProcess(windows.SYNCHRONIZE, false, uint32(pid))
	if errors.Is(err, windows.ERROR_INVALID_PARAMETER) {
		return nil // The parent has already exited.
	}
	if err != nil {
		return fmt.Errorf("open frps restart parent: %w", err)
	}
	defer windows.CloseHandle(parent)
	state, err := windows.WaitForSingleObject(parent, 10000)
	if err != nil || state != windows.WAIT_OBJECT_0 {
		return fmt.Errorf("frps restart parent did not exit: %v", err)
	}
	return nil
}

// pidAlive is a no-op on Windows. PID files are a Unix convention used
// by the systemd deployment; portable Go cannot probe process liveness
// on Windows without platform-specific APIs. Any existing PID file is
// treated as stale and allowed to be overwritten.
func pidAlive(pid int) bool {
	return false
}
