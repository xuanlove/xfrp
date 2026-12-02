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

//go:build !windows

package main

import "syscall"

// pidAlive reports whether the given PID is currently running. It sends
// signal 0, which does not kill the process but checks for existence and
// permission. nil and EPERM (process exists but we lack permission to
// signal it) are both treated as alive, so a real instance is never
// clobbered. ESRCH (no such process) means the PID is not running.
func pidAlive(pid int) bool {
	if err := syscall.Kill(pid, 0); err == nil || err == syscall.EPERM {
		return true
	}
	return false
}

func waitForRestartParent() error { return nil }
