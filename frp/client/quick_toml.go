package client

import (
	"bytes"
	"encoding/json"
	"errors"
	"path/filepath"
	"reflect"
	"sort"
	"strings"

	"github.com/pelletier/go-toml/v2/unstable"

	"github.com/fatedier/frp/client/configmgmt"
	"github.com/fatedier/frp/pkg/config"
	v1 "github.com/fatedier/frp/pkg/config/v1"
)

var errUnsafeTOML = errors.New("无法无损编辑此 TOML，请手动修改配置")

func parseQuick(data []byte) (*v1.ClientConfig, error) {
	if bytes.Contains(data, []byte("{{")) {
		return nil, errors.New("模板配置只支持试连")
	}
	var c v1.ClientConfig
	if config.LoadConfigure(data, &c, true, "toml") != nil || c.Complete() != nil {
		return nil, errUnsafeTOML
	}
	if c.Auth.Method != "token" || c.Auth.TokenSource != nil || !reflect.DeepEqual(c.Auth.OIDC, v1.AuthOIDCClientConfig{}) {
		return nil, errors.New("动态凭据或 OIDC 配置只支持试连")
	}
	if configmgmt.MaskedToken(c.Auth.Token) {
		return nil, errors.New("原文件的凭据为掩码，不能自动保存或恢复")
	}
	return &c, nil
}

func tomlPath(n *unstable.Node) (string, error) {
	var parts []string
	for it := n.Key(); it.Next(); {
		key := string(it.Node().Data)
		if strings.Contains(key, ".") {
			return "", errUnsafeTOML
		}
		parts = append(parts, key)
	}
	return strings.Join(parts, "."), nil
}

// Edit only scalar values, inserting omitted keys under their nearest table.
// Refuse ambiguous shapes instead of serializing a completed client config.
func patchQuick(data []byte, target *v1.ClientCommonConfig) ([]byte, []string, error) {
	before, err := parseQuick(data)
	if err != nil {
		return nil, nil, err
	}
	if target.Auth.TokenSource != nil || target.Auth.Method != "token" || configmgmt.MaskedToken(target.Auth.Token) {
		return nil, nil, errUnsafeTOML
	}
	keys := configmgmt.ChangedFields(&before.ClientCommonConfig, target)
	values := configmgmt.ConnectionFields(target)
	type edit struct {
		start, end int
		value      string
	}
	var edits []edit
	missing := map[string]string{}
	for _, key := range keys {
		literal, err := json.Marshal(values[key])
		if err != nil {
			return nil, nil, errUnsafeTOML
		}
		missing[key] = string(literal)
	}
	sections := map[string]int{"": 0}
	table := ""
	var parser unstable.Parser
	parser.Reset(data)
	for parser.NextExpression() {
		n := parser.Expression()
		key, err := tomlPath(n)
		if err != nil {
			return nil, nil, err
		}
		if n.Kind == unstable.Table || n.Kind == unstable.ArrayTable {
			table = key
			if table == "auth" || table == "transport" || table == "transport.tls" {
				if n.Kind != unstable.Table {
					return nil, nil, errUnsafeTOML
				}
				it := n.Key()
				it.Next()
				pos := int(it.Node().Raw.Offset)
				if end := bytes.IndexByte(data[pos:], '\n'); end >= 0 {
					sections[table] = pos + end + 1
				} else {
					sections[table] = len(data)
				}
			}
			continue
		}
		if table != "" {
			key = table + "." + key
		}
		if replacement, ok := missing[key]; ok {
			v := n.Value()
			r := v.Raw
			if v.Kind == unstable.Bool {
				r = parser.Range(v.Data)
			}
			if r.Length == 0 || (v.Kind != unstable.Integer && v.Kind != unstable.String && v.Kind != unstable.Bool) {
				return nil, nil, errUnsafeTOML
			}
			edits = append(edits, edit{int(r.Offset), int(r.Offset + r.Length), replacement})
			delete(missing, key)
		}
	}
	if parser.Error() != nil {
		return nil, nil, errUnsafeTOML
	}
	newline := "\n"
	if bytes.Contains(data, []byte("\r\n")) {
		newline = "\r\n"
	}
	inserts := map[int]string{}
	for _, key := range keys {
		literal, ok := missing[key]
		if !ok {
			continue
		}
		field, pos := key, 0
		for _, prefix := range []string{"transport.tls", "transport", "auth"} {
			if at, found := sections[prefix]; found && strings.HasPrefix(key, prefix+".") {
				field = strings.TrimPrefix(key, prefix+".")
				pos = at
				break
			}
		}
		if pos == len(data) && pos > 0 && data[pos-1] != '\n' && inserts[pos] == "" {
			inserts[pos] = newline
		}
		inserts[pos] += field + " = " + literal + newline
	}
	for at, chunk := range inserts {
		edits = append(edits, edit{at, at, chunk})
	}
	sort.Slice(edits, func(i, j int) bool { return edits[i].start < edits[j].start })
	var out bytes.Buffer
	offset := 0
	for _, e := range edits {
		if e.start < offset || e.end > len(data) {
			return nil, nil, errUnsafeTOML
		}
		out.Write(data[offset:e.start])
		out.WriteString(e.value)
		offset = e.end
	}
	out.Write(data[offset:])
	after, err := parseQuick(out.Bytes())
	if err != nil || len(configmgmt.ChangedFields(&after.ClientCommonConfig, target)) != 0 ||
		!reflect.DeepEqual(before.Proxies, after.Proxies) || !reflect.DeepEqual(before.Visitors, after.Visitors) ||
		!reflect.DeepEqual(before.MetricsServer, after.MetricsServer) ||
		!reflect.DeepEqual(before.WebServer, after.WebServer) || !reflect.DeepEqual(before.Store, after.Store) ||
		!reflect.DeepEqual(before.IncludeConfigFiles, after.IncludeConfigFiles) {
		return nil, nil, errUnsafeTOML
	}
	return out.Bytes(), keys, nil
}

func quickPath(path string) (string, error) {
	if path == "" || !strings.EqualFold(filepath.Ext(path), ".toml") || strings.HasPrefix(path, "\\\\") || strings.Contains(path, "://") {
		return "", errors.New("仅支持有明确来源的普通本地 TOML 文件")
	}
	p, err := filepath.Abs(path)
	if err != nil {
		return "", errUnsafeTOML
	}
	return p, nil
}
