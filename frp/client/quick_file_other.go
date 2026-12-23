//go:build !windows

package client

import "os"

func privateTemp(dir string) (*os.File, error) {
	return os.CreateTemp(dir, ".xfrpc-*")
}
