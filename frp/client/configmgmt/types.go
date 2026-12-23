package configmgmt

import (
	"errors"
	"time"

	"github.com/fatedier/frp/client/proxy"
	v1 "github.com/fatedier/frp/pkg/config/v1"
)

var (
	ErrInvalidArgument = errors.New("invalid argument")
	ErrNotFound        = errors.New("not found")
	ErrConflict        = errors.New("conflict")
	ErrStoreDisabled   = errors.New("store disabled")
	ErrApplyConfig     = errors.New("apply config failed")
)

// QuickState reports connection and disk state independently. No secret is returned.
type QuickState struct {
	Connected bool     `json:"connected"`
	Address   string   `json:"address"`
	Port      int      `json:"port"`
	File      string   `json:"file"`
	Backup    string   `json:"backup,omitempty"`
	Changes   []string `json:"changes,omitempty"`
	Trial     string   `json:"trial,omitempty"`
	Restore   string   `json:"restore,omitempty"`
	Reason    string   `json:"reason,omitempty"`
	Disk      string   `json:"disk"`
}

type QuickManager interface {
	TrialQuickConfig(current, next *v1.ClientCommonConfig) (QuickState, error)
	QuickConfigState() QuickState
	ConfirmQuickConfig(id string, restore bool) (QuickState, error)
}

type ConfigManager interface {
	QuickManager
	ReloadFromFile(strict bool) error

	ReadConfigFile() (string, error)
	WriteConfigFile(content []byte) error

	GetProxyStatus() []*proxy.WorkingStatus
	IsStoreProxyEnabled(name string) bool
	StoreEnabled() bool

	GetProxyConfig(name string) (v1.ProxyConfigurer, bool)
	GetVisitorConfig(name string) (v1.VisitorConfigurer, bool)

	ListStoreProxies() ([]v1.ProxyConfigurer, error)
	GetStoreProxy(name string) (v1.ProxyConfigurer, error)
	CreateStoreProxy(cfg v1.ProxyConfigurer) (v1.ProxyConfigurer, error)
	UpdateStoreProxy(name string, cfg v1.ProxyConfigurer) (v1.ProxyConfigurer, error)
	DeleteStoreProxy(name string) error

	ListStoreVisitors() ([]v1.VisitorConfigurer, error)
	GetStoreVisitor(name string) (v1.VisitorConfigurer, error)
	CreateStoreVisitor(cfg v1.VisitorConfigurer) (v1.VisitorConfigurer, error)
	UpdateStoreVisitor(name string, cfg v1.VisitorConfigurer) (v1.VisitorConfigurer, error)
	DeleteStoreVisitor(name string) error

	// GetCommonConfig returns the current ClientCommonConfig in use.
	// The caller must not mutate the returned object without cloning it first.
	GetCommonConfig() *v1.ClientCommonConfig

	GracefulClose(d time.Duration)
}
