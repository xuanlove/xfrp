package client

import (
	"bytes"
	"crypto/rand"
	"crypto/sha256"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"strings"

	"github.com/fatedier/frp/client/configmgmt"
	v1 "github.com/fatedier/frp/pkg/config/v1"
)

const quickLimit = 8 << 20
const backupPrefix = "# XFrp quick backup v1 "

var (
	errQuickChanged = fmt.Errorf("%w: 文件已变更，请核对后重新试连", configmgmt.ErrConflict)
	errQuickWrite   = errors.New("写入失败，请检查目录权限、文件占用和剩余空间")
)

type quickTrial struct {
	id                string
	common            *v1.ClientCommonConfig
	original, updated []byte
	info              os.FileInfo
	changes           []string
	reason            string
}

func readQuick(path string, writable bool) ([]byte, os.FileInfo, error) {
	info, err := os.Lstat(path)
	if err != nil || !info.Mode().IsRegular() || info.Size() > quickLimit+512 {
		return nil, nil, errors.New("配置必须是可读的普通文件，不能是链接或超大文件")
	}
	mode := os.O_RDONLY
	if writable {
		if info.Mode().Perm()&0222 == 0 {
			return nil, nil, errors.New("配置文件只读，无法保存")
		}
		mode = os.O_RDWR
	}
	f, err := os.OpenFile(path, mode, 0)
	if err != nil {
		return nil, nil, errors.New("配置文件不可读写，请检查权限")
	}
	defer f.Close()
	opened, err := f.Stat()
	if err != nil || !os.SameFile(info, opened) {
		return nil, nil, errQuickChanged
	}
	data, err := io.ReadAll(io.LimitReader(f, quickLimit+513))
	if err != nil || int64(len(data)) != info.Size() {
		return nil, nil, errQuickChanged
	}
	return data, info, nil
}

func (m *serviceConfigManager) TrialQuickConfig(current, next *v1.ClientCommonConfig) (configmgmt.QuickState, error) {
	m.fileMu.Lock()
	defer m.fileMu.Unlock()
	t := &quickTrial{common: next, id: rand.Text()}
	path, err := quickPath(m.svr.configFilePath)
	if err == nil {
		t.original, t.info, err = readQuick(path, true)
	}
	if err == nil {
		t.updated, t.changes, err = patchQuick(t.original, next)
	}
	if err != nil {
		t.reason = err.Error()
	}
	if err = m.applyCommonConfig(current, next); err != nil {
		return configmgmt.QuickState{}, err
	}
	m.trial = t
	return m.quickState(), nil
}

func (m *serviceConfigManager) QuickConfigState() configmgmt.QuickState {
	m.fileMu.Lock()
	defer m.fileMu.Unlock()
	return m.quickState()
}

func (m *serviceConfigManager) online() bool {
	ctl := m.svr.currentController()
	if ctl == nil {
		return false
	}
	select {
	case <-ctl.Done():
		return false
	default:
		return true
	}
}

func (m *serviceConfigManager) quickState() configmgmt.QuickState {
	current := m.svr.getCommon()
	s := configmgmt.QuickState{Connected: m.online(), Address: current.ServerAddr, Port: current.ServerPort, Disk: "unknown"}
	path, err := quickPath(m.svr.configFilePath)
	if err != nil {
		s.Reason = err.Error()
		return s
	}
	s.File = path
	data, info, err := readQuick(path, false)
	if err != nil {
		s.Reason = err.Error()
		return s
	}
	disk, err := parseQuick(data)
	if err != nil {
		s.Reason = err.Error()
		return s
	}
	s.Changes = configmgmt.ChangedFields(&disk.ClientCommonConfig, current)
	s.Disk = "saved"
	if len(s.Changes) > 0 {
		s.Disk = "different"
	}
	if info.Mode().Perm()&0222 == 0 {
		s.Reason = "配置文件只读，无法保存或恢复"
		return s
	}
	if _, id, ok := quickBackup(path, data); ok {
		s.Backup = path + ".quick.bak"
		s.Restore = id
	}
	if t := m.trial; t != nil && t.common == current {
		switch {
		case t.reason != "":
			s.Reason = t.reason
		case !os.SameFile(t.info, info) || !bytes.Equal(data, t.original):
			s.Reason = errQuickChanged.Error()
		case !s.Connected:
			s.Reason = "连接中断，暂时不能保存"
		case len(t.changes) > 0:
			s.Trial = t.id
		}
	}
	return s
}

func quickDigest(data []byte) string { return fmt.Sprintf("%x", sha256.Sum256(data)) }

// Store the pre-save TOML verbatim under a single comment. Bind recovery to
// both revisions, including after a process restart.
func quickBackup(path string, current []byte) ([]byte, string, bool) {
	raw, _, err := readQuick(path+".quick.bak", false)
	if err != nil {
		return nil, "", false
	}
	header, old, ok := bytes.Cut(raw, []byte("\n"))
	if !ok || string(header) != backupPrefix+quickDigest(current)+" "+quickDigest(old) {
		return nil, "", false
	}
	if _, err := parseQuick(old); err != nil {
		return nil, "", false
	}
	return old, quickDigest(raw), true
}

func (m *serviceConfigManager) ConfirmQuickConfig(id string, restore bool) (configmgmt.QuickState, error) {
	m.fileMu.Lock()
	defer m.fileMu.Unlock()
	var empty configmgmt.QuickState
	path, err := quickPath(m.svr.configFilePath)
	if err != nil {
		return empty, err
	}
	data, info, err := readQuick(path, true)
	if err != nil {
		return empty, err
	}
	var next []byte
	if restore {
		old, version, ok := quickBackup(path, data)
		if !ok || version != id {
			return empty, errQuickChanged
		}
		next = old
	} else {
		t := m.trial
		if t == nil || id != t.id || t.reason != "" || len(t.changes) == 0 || t.common != m.svr.getCommon() || !m.online() {
			return empty, fmt.Errorf("%w: 试连已失效或未连接，请重新试连", configmgmt.ErrConflict)
		}
		if !os.SameFile(t.info, info) || !bytes.Equal(t.original, data) {
			return empty, errQuickChanged
		}
		next = t.updated
	}
	if err := commitQuick(path, data, next, info, restore); err != nil {
		return empty, err
	}
	m.trial = nil
	return m.quickState(), nil
}

// Stage in the target directory. The file is private before any bytes are
// written, including on Windows where chmod(0600) alone cannot set an ACL.
func stageQuick(path string, data []byte) (string, error) {
	f, err := privateTemp(filepath.Dir(path))
	if err != nil {
		return "", errQuickWrite
	}
	name := f.Name()
	_, err = f.Write(data)
	if err == nil {
		err = f.Sync()
	}
	if closeErr := f.Close(); err == nil {
		err = closeErr
	}
	if err == nil {
		b, _, readErr := readQuick(name, false)
		if readErr == nil && bytes.Equal(b, data) {
			return name, nil
		}
	}
	os.Remove(name)
	return "", errQuickWrite
}

func commitQuick(path string, old, next []byte, info os.FileInfo, restore bool) error {
	if len(next) > quickLimit {
		return errUnsafeTOML
	}
	if _, err := parseQuick(next); err != nil {
		return err
	}
	staged, err := stageQuick(path, next)
	if err != nil {
		return err
	}
	defer os.Remove(staged)
	unchanged := func() bool {
		actual, stat, err := readQuick(path, true)
		return err == nil && os.SameFile(info, stat) && bytes.Equal(actual, old)
	}
	if !restore {
		backup := path + ".quick.bak"
		if b, _, err := readQuick(backup, false); err == nil {
			if !strings.HasPrefix(string(b), backupPrefix) {
				return errors.New("备份路径已有其他文件，请先移走")
			}
		} else if _, err := os.Lstat(backup); !errors.Is(err, os.ErrNotExist) {
			return errors.New("备份路径不可用")
		}
		header := backupPrefix + quickDigest(next) + " " + quickDigest(old) + "\n"
		tmp, err := stageQuick(path, append([]byte(header), old...))
		if err != nil {
			return err
		}
		defer os.Remove(tmp)
		if !unchanged() {
			return errQuickChanged
		}
		if os.Rename(tmp, backup) != nil {
			return errQuickWrite
		}
	}
	if !unchanged() {
		return errQuickChanged
	}
	if os.Rename(staged, path) != nil {
		return errQuickWrite
	}
	actual, _, err := readQuick(path, false)
	if err == nil && !bytes.Equal(actual, next) {
		return errQuickChanged
	}
	if err == nil {
		_, err = parseQuick(actual)
	}
	if err != nil {
		rollback, e := stageQuick(path, old)
		if e == nil {
			defer os.Remove(rollback)
			if os.Rename(rollback, path) == nil {
				return errors.New("写后复核失败，原文件已恢复")
			}
		}
		return errors.New("写后复核失败，请检查备份，暂勿重启")
	}
	return nil
}
