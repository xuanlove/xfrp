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
	"crypto/sha256"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"strconv"
	"strings"

	"github.com/fatedier/frp/pkg/util/util"
)

const startupJournalSuffix = ".xfrp-startup"
const rejectedRevisionSuffix = ".xfrp-rejected"

type configStartupCandidate struct {
	Digest   [32]byte
	Revision int64
	Started  bool
}

type configStartupJournal struct {
	Previous   []byte
	Candidates []configStartupCandidate
}

func readStartupJournal(path string) (*configStartupJournal, error) {
	data, err := os.ReadFile(path + startupJournalSuffix)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var journal configStartupJournal
	if err := json.Unmarshal(data, &journal); err != nil {
		return nil, fmt.Errorf("read startup journal: %w", err)
	}
	if journal.Previous == nil || len(journal.Candidates) == 0 {
		return nil, fmt.Errorf("invalid startup journal")
	}
	return &journal, nil
}

func (j *configStartupJournal) candidate(raw []byte) *configStartupCandidate {
	digest := sha256.Sum256(raw)
	for i := range j.Candidates {
		if j.Candidates[i].Digest == digest {
			return &j.Candidates[i]
		}
	}
	return nil
}

func (j *configStartupJournal) save(path string) error {
	data, err := json.Marshal(j)
	if err != nil {
		return err
	}
	return util.AtomicWriteFile(path+startupJournalSuffix, data, 0o600)
}

func stageConfigStartup(path string, previous, candidate []byte, revision int64) error {
	prior, err := readStartupJournal(path)
	if err != nil {
		return err
	}
	journal := configStartupJournal{Previous: previous}
	if prior != nil {
		if current := prior.candidate(previous); current != nil {
			journal.Previous = prior.Previous
			// Preserve the current candidate if atomically replacing the config fails.
			journal.Candidates = append(journal.Candidates, *current)
		}
	}
	journal.Candidates = append(journal.Candidates, configStartupCandidate{
		Digest: sha256.Sum256(candidate), Revision: revision,
	})
	return journal.save(path)
}

func pendingConfigStartup(path string) (*configStartupJournal, *configStartupCandidate, error) {
	if path == "" {
		return nil, nil, nil
	}
	journal, err := readStartupJournal(path)
	if err != nil || journal == nil {
		return nil, nil, err
	}
	raw, err := os.ReadFile(path)
	if err != nil {
		return nil, nil, err
	}
	return journal, journal.candidate(raw), nil
}

// BeginConfigStartup records the first startup attempt before opening listeners.
// An interrupted attempt is recovered automatically when a supervisor restarts frps.
func BeginConfigStartup(path string) error {
	journal, candidate, err := pendingConfigStartup(path)
	if err != nil || candidate == nil {
		return err
	}
	if candidate.Started {
		return restoreConfigStartup(path, journal, candidate.Revision)
	}
	candidate.Started = true
	return journal.save(path)
}

// RecoverConfigStartup restores the previous configuration and re-executes
// frps so any listeners acquired by the failed candidate are released.
func RecoverConfigStartup(path string) error {
	journal, candidate, err := pendingConfigStartup(path)
	if err != nil || candidate == nil || !candidate.Started {
		return err
	}
	if err := restoreConfigStartup(path, journal, candidate.Revision); err != nil {
		return err
	}
	return restartProcess()
}

func restoreConfigStartup(path string, journal *configStartupJournal, revision int64) error {
	if revision > rejectedConfigRevision(path) {
		if err := util.AtomicWriteFile(path+rejectedRevisionSuffix, []byte(strconv.FormatInt(revision, 10)), 0o600); err != nil {
			return err
		}
	}
	return util.AtomicWriteFile(path, journal.Previous, 0o600)
}

// FinishConfigStartup clears the rollback journal after startup has succeeded.
func FinishConfigStartup(path string) error {
	if path == "" {
		return nil
	}
	if err := os.Remove(path + startupJournalSuffix); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}
	return nil
}

func rejectedConfigRevision(path string) int64 {
	if path == "" {
		return 0
	}
	data, err := os.ReadFile(path + rejectedRevisionSuffix)
	if err != nil {
		return 0
	}
	revision, _ := strconv.ParseInt(strings.TrimSpace(string(data)), 10, 64)
	return max(0, revision)
}
