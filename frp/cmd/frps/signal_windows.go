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

import "os"

// registerReloadSignal is a no-op on Windows because SIGHUP is not
// available. Config reload must be triggered through the HTTP admin
// API (POST /api/v2/admin/reload) instead.
func registerReloadSignal(ch chan<- os.Signal) {
	// no-op
}

// isReloadSignal always returns false on Windows because there is no
// reload signal.
func isReloadSignal(sig os.Signal) bool {
	return false
}
