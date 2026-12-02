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
	"os"
	"path/filepath"
	"testing"
)

func TestInterruptedConfigStartupRestoresLastWorkingConfig(t *testing.T) {
	file := filepath.Join(t.TempDir(), "frps.toml")
	original := []byte("xfrpConfigVersion = 3\n")
	first := []byte("xfrpConfigVersion = 4\n")
	second := []byte("xfrpConfigVersion = 5\n")
	if err := stageConfigStartup(file, original, first, 4); err != nil {
		t.Fatal(err)
	}
	if err := stageConfigStartup(file, first, second, 5); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(file, second, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := BeginConfigStartup(file); err != nil {
		t.Fatal(err)
	}
	if err := BeginConfigStartup(file); err != nil {
		t.Fatal(err)
	}
	restored, err := os.ReadFile(file)
	if err != nil || string(restored) != string(original) || rejectedConfigRevision(file) != 5 {
		t.Fatalf("expected version 3 restored and 5 rejected, got %q, %d, %v", restored, rejectedConfigRevision(file), err)
	}
	if err := FinishConfigStartup(file); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(file + startupJournalSuffix); !os.IsNotExist(err) {
		t.Fatalf("finished startup still has a journal: %v", err)
	}
}

func TestConfigStartupIgnoresCandidateNeverWritten(t *testing.T) {
	file := filepath.Join(t.TempDir(), "frps.toml")
	original := []byte("xfrpConfigVersion = 1\n")
	active := []byte("xfrpConfigVersion = 2\n")
	unwritten := []byte("xfrpConfigVersion = 3\n")
	if err := stageConfigStartup(file, original, active, 2); err != nil {
		t.Fatal(err)
	}
	if err := stageConfigStartup(file, active, unwritten, 3); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(file, active, 0o600); err != nil {
		t.Fatal(err)
	}
	if err := BeginConfigStartup(file); err != nil {
		t.Fatal(err)
	}
	if err := FinishConfigStartup(file); err != nil {
		t.Fatal(err)
	}
	if err := BeginConfigStartup(file); err != nil || rejectedConfigRevision(file) != 0 {
		t.Fatalf("successful startup did not clear the candidate: %v", err)
	}
}
