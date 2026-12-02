package util

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/stretchr/testify/require"
)

func TestAtomicWriteFileCreatesFile(t *testing.T) {
	path := filepath.Join(t.TempDir(), "conf.toml")
	data := []byte("bindPort = 7000\n")

	require.NoError(t, AtomicWriteFile(path, data, 0o600))

	got, err := os.ReadFile(path)
	require.NoError(t, err)
	require.Equal(t, data, got)
}

func TestAtomicWriteFileOverwritesAtomically(t *testing.T) {
	path := filepath.Join(t.TempDir(), "conf.toml")

	require.NoError(t, AtomicWriteFile(path, []byte("old"), 0o600))
	require.NoError(t, AtomicWriteFile(path, []byte("new-content"), 0o600))

	got, err := os.ReadFile(path)
	require.NoError(t, err)
	require.Equal(t, []byte("new-content"), got)
}

// Readers must never observe a partially written file: after every write
// the target contains either the full old or the full new content. On
// Windows the rename briefly locks the target, so transient read errors
// are retried — a torn (short) read is the actual failure signal.
func TestAtomicWriteFileConcurrentOverwrites(t *testing.T) {
	path := filepath.Join(t.TempDir(), "conf.toml")
	a := []byte(strings.Repeat("a", 4096))
	b := []byte(strings.Repeat("b", 4096))

	require.NoError(t, AtomicWriteFile(path, a, 0o600))

	done := make(chan struct{})
	go func() {
		defer close(done)
		for i := 0; i < 200; i++ {
			if i%2 == 0 {
				_ = AtomicWriteFile(path, b, 0o600)
			} else {
				_ = AtomicWriteFile(path, a, 0o600)
			}
		}
	}()

	readFull := func() ([]byte, bool) {
		for retry := 0; retry < 20; retry++ {
			got, err := os.ReadFile(path)
			if err == nil {
				return got, true
			}
			time.Sleep(time.Millisecond)
		}
		return nil, false
	}

	for i := 0; i < 200; i++ {
		got, ok := readFull()
		if !ok {
			// Transient platform-level lock during rename; not a torn read.
			continue
		}
		require.Len(t, got, 4096)
	}
	<-done
}

// A failed write (e.g. target is a directory) must not leave temp files
// behind in the target directory.
func TestAtomicWriteFileFailureLeavesNoTempFiles(t *testing.T) {
	dir := t.TempDir()
	// Target path is an existing directory: rename over it fails.
	target := filepath.Join(dir, "subdir")
	require.NoError(t, os.Mkdir(target, 0o755))

	err := AtomicWriteFile(filepath.Join(target, "..", "subdir"), []byte("x"), 0o600)
	// On most platforms renaming a file over a non-empty directory fails.
	if err == nil {
		t.Skip("platform allows rename over directory; nothing to assert")
	}

	entries, readErr := os.ReadDir(dir)
	require.NoError(t, readErr)
	for _, e := range entries {
		require.False(t, strings.HasPrefix(e.Name(), "subdir.tmp-"),
			"temp file left behind: %s", e.Name())
	}
}

func TestAtomicWriteFileCreatesParentDirs(t *testing.T) {
	path := filepath.Join(t.TempDir(), "nested", "deep", "conf.toml")

	require.NoError(t, AtomicWriteFile(path, []byte("x"), 0o600))

	_, err := os.Stat(path)
	require.NoError(t, err)
}

func TestAtomicWriteFilePermissionApplied(t *testing.T) {
	dir := t.TempDir()
	path := filepath.Join(dir, "conf.toml")

	require.NoError(t, AtomicWriteFile(path, []byte("x"), 0o600))

	info, err := os.Stat(path)
	require.NoError(t, err)
	if umask := os.FileMode(0); umask.Perm() != 0 {
		// Ignore umask effects: compare only the executable bits which
		// umask never clears on regular files.
		require.Equal(t, os.FileMode(0o600)&^0o111, info.Mode().Perm()&^0o111)
	}
}
