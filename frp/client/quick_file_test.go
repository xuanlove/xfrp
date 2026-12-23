package client

import (
	"bytes"
	"errors"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestQuickPatchKeepsLocalTablesAndSources(t *testing.T) {
	const prefix = "# original\r\nserverPort = 7000 # bind\r\nincludes = [\"more/*.toml\"]\r\n" +
		"[auth]\r\ntoken = 'old' # note\r\n[transport]\r\ntcpMux = true\r\n[transport.tls] # CA\r\nenable = true\r\n"
	const local = "[metricsServer]\r\nport = 7601\r\npassword = 'monitor'\r\n[webServer]\r\nport = 7600\r\npassword = 'local'\r\n[store]\r\npath = 'local.json'\r\n" +
		"[[proxies]]\r\nname = 'echo'\r\ntype = 'tcp'\r\nlocalPort = 80\r\nremotePort = 19999\r\n" +
		"[[visitors]]\r\nname = 'visitor'\r\ntype = 'stcp'\r\nserverName = 'other'\r\nbindPort = 19998\r\n"
	orig := []byte(prefix + local)
	c, err := parseQuick(orig)
	if err != nil {
		t.Fatal(err)
	}
	target := c.ClientCommonConfig
	target.ServerAddr = "example.invalid"
	target.ServerPort = 7101
	target.Auth.Token = "new\"with\\escapes\t测试"
	target.Transport.TLS.UseSystemCa = true
	target.Transport.TLS.ServerName = "example.invalid"
	target.Transport.TLS.TrustedCaFile = "C:\\local\\certificate.pem"
	off := false
	target.Transport.TCPMux = &off
	out, keys, err := patchQuick(orig, &target)
	if err != nil {
		t.Fatal(err)
	}
	if len(keys) != 7 || !bytes.HasSuffix(out, []byte(local)) || !bytes.Contains(out, []byte("7101 # bind\r\n")) ||
		!bytes.Contains(out, []byte("# note\r\n")) || strings.Contains(strings.ReplaceAll(string(out), "\r\n", ""), "\n") {
		t.Fatalf("local data or formatting changed, fields %v", keys)
	}
	again, keys, err := patchQuick(out, &target)
	if err != nil || len(keys) > 0 || !bytes.Equal(out, again) {
		t.Fatal("second patch was not a no-op", err)
	}
}

func TestQuickRejectsUnsafeConfigurations(t *testing.T) {
	for _, path := range []string{"", "a.yml", "a.ini", "a.json", "https://host/file.toml"} {
		if _, err := quickPath(path); err == nil {
			t.Fatal("unexpected path", path)
		}
	}
	c, err := parseQuick([]byte("serverPort=7000\n"))
	if err != nil {
		t.Fatal(err)
	}
	c.Auth.Token = "new"
	for _, input := range []string{"# {{ .Envs.API }}", "auth.token='[PROTECTED]'", "auth.method='oidc'", "auth.tokenSource.file.path='source'", "auth={token='old'}", "serverPort=bad", "unknownField=true"} {
		if _, _, err := patchQuick([]byte(input), &c.ClientCommonConfig); err == nil {
			t.Errorf("accepted %q", input)
		}
	}
	for _, masked := range []string{"[PROTECTED]", "******", "••••••", "{{ .Envs.SECRET }}"} {
		c.Auth.Token = masked
		if _, _, err := patchQuick([]byte("serverPort=7000"), &c.ClientCommonConfig); err == nil {
			t.Errorf("accepted %q", masked)
		}
	}
}

func TestQuickConflictsAndBackupIntegrity(t *testing.T) {
	path := filepath.Join(t.TempDir(), "client.toml")
	old, next := []byte("serverPort=7000\n"), []byte("serverPort=7001\n")
	write := func(p string, data []byte) {
		t.Helper()
		if err := os.WriteFile(p, data, 0600); err != nil {
			t.Fatal(err)
		}
	}
	write(path, old)
	_, info, err := readQuick(path, true)
	if err != nil {
		t.Fatal(err)
	}
	write(path, next)
	if err := commitQuick(path, old, next, info, false); !errors.Is(err, errQuickChanged) {
		t.Fatal("expected conflict", err)
	}
	write(path, old)
	backup := path + ".quick.bak"
	write(backup, []byte("unrelated"))
	if err := commitQuick(path, old, next, info, false); err == nil {
		t.Fatal("overwrote unrelated backup")
	}
	if b, _ := os.ReadFile(path); !bytes.Equal(b, old) {
		t.Fatal("lost original on failure")
	}
	if err := os.Remove(backup); err != nil {
		t.Fatal(err)
	}
	if err := commitQuick(path, old, next, info, false); err != nil {
		t.Fatal(err)
	}
	if got, _, ok := quickBackup(path, next); !ok || !bytes.Equal(got, old) {
		t.Fatal("invalid backup")
	}
	if _, _, ok := quickBackup(path, old); ok {
		t.Fatal("wrong revision accepted")
	}
	b, _ := os.ReadFile(backup)
	write(backup, append(b, ' '))
	if _, _, ok := quickBackup(path, next); ok {
		t.Fatal("corrupt backup accepted")
	}
}

func TestQuickNoLinks(t *testing.T) {
	path := filepath.Join(t.TempDir(), "client.toml")
	if err := os.WriteFile(path, []byte("serverPort=7000"), 0600); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(path, path+".link"); err != nil {
		t.Skip("symlink not supported by test host")
	}
	if _, _, err := readQuick(path+".link", true); err == nil {
		t.Fatal("symlink accepted")
	}
}
