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

package util

import (
	"fmt"
	"os"
	"path/filepath"
)

// AtomicWriteFile writes data to the file at path atomically.
//
// It writes to a uniquely-named temporary file in the same directory as the
// target (required for the rename to be atomic on the same filesystem),
// fsyncs the temp file to flush data to disk, then renames it over the
// target. This guarantees that readers of the target file never observe a
// partially-written file: they see either the old content or the new
// content in its entirety.
//
// The temp file is created with a random suffix so concurrent
// AtomicWriteFile calls on the same target do not race on the same temp
// path. On any error the temp file is removed.
//
// perm controls the file mode of both the temp file and the final target
// (applied via os.Chmod after rename on platforms where Rename does not
// preserve the source mode).
//
// Note: for full POSIX crash consistency the parent directory should also
// be fsynced after the rename so the directory entry update is durable.
// That is intentionally omitted here for cross-platform simplicity; the
// temp-file fsync already protects against the most common failure mode
// (power loss leaving a partial target file).
func AtomicWriteFile(path string, data []byte, perm os.FileMode) error {
	dir := filepath.Dir(path)
	base := filepath.Base(path)

	// Ensure the parent directory exists.
	if err := os.MkdirAll(dir, 0o755); err != nil {
		return fmt.Errorf("failed to create directory: %w", err)
	}

	// Create a uniquely-named temp file in the same directory. The pattern
	// prefix ensures the temp file is easy to identify if a crash leaves it
	// behind; os.CreateTemp replaces the trailing "*" with a random string.
	tmpPath := base + ".tmp-*"
	f, err := os.CreateTemp(dir, tmpPath)
	if err != nil {
		return fmt.Errorf("failed to create temp file: %w", err)
	}
	tmpName := f.Name()
	cleanup := func() { os.Remove(tmpName) }

	// Write the full payload.
	if _, err := f.Write(data); err != nil {
		f.Close()
		cleanup()
		return fmt.Errorf("failed to write temp file: %w", err)
	}

	// fsync the temp file so the data reaches durable storage before the
	// rename. Without this, a crash right after rename could leave the
	// target file with zero length or partial content on disk.
	if err := f.Sync(); err != nil {
		f.Close()
		cleanup()
		return fmt.Errorf("failed to sync temp file: %w", err)
	}

	if err := f.Close(); err != nil {
		cleanup()
		return fmt.Errorf("failed to close temp file: %w", err)
	}

	// Apply the requested file mode to the temp file before rename.
	if err := os.Chmod(tmpName, perm); err != nil {
		cleanup()
		return fmt.Errorf("failed to chmod temp file: %w", err)
	}

	// Atomically replace the target. On Linux/macOS rename(2) is atomic on
	// the same filesystem; on Windows os.Rename uses MoveFileEx with
	// MOVEFILE_REPLACE_EXISTING.
	if err := os.Rename(tmpName, path); err != nil {
		cleanup()
		return fmt.Errorf("failed to rename temp file: %w", err)
	}

	return nil
}
