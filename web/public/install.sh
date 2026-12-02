#!/usr/bin/env bash
# =============================================================================
# XFrp (xfrps) Linux 一键安装脚本
#
# 功能：
#   - 自动检测当前 Linux 系统的 CPU 架构（支持 10 种发布目标）
#   - 自动检测发行版，优先安装为 systemd 服务
#   - 交互式引导配置 bindPort / token / dashboard / 心跳上报
#   - 支持命令行参数跳过交互，便于自动化
#   - 检测已有安装：已安装时提示选择 覆盖安装 / 卸载安装 / 放弃安装
#     （覆盖安装会强制手动选择 全新安装 / 沿用旧配置安装）
#     （全新安装：忽略现有 frps.toml，使用传入参数与默认值）
#     （沿用旧配置：保留现有 frps.toml，只更新指定的 TLS 设置）
#     （非交互/管道模式默认覆盖安装；覆盖方式可加 --fresh / --inherit 跳过选择）
#
# 用法：
#   curl -fsSL https://<domain>/install.sh | bash
#   curl -fsSL https://<domain>/install.sh | bash -s -- --download-base https://<domain>/release
#
# 主要参数（均可交互补全）：
#   --download-base <url>   发布包下载基础 URL（如 https://domain/release）
#   --version <ver>         版本号，默认 0.70.1
#   --package-sha256 <hex>  从可信渠道获取的发布包 SHA-256（可选，优先于 HTTPS 清单）
#   --dashboard-bind <addr>  默认监听 127.0.0.1；配置 Dashboard TLS 时可监听外网
#   --dashboard-tls-cert <path> / --dashboard-tls-key <path>
#   --tls-cert <path> / --tls-key <path>  frp 传输服务端证书和私钥
#   --tls-server-name <name> / --tls-ca <path>  证书名称及可选的私有 CA
#   --install-dir <path>    安装目录，默认 /usr/local/xfrp
#   --bind-port <port>      frps 监听端口，默认 7000
#   --token <str>           frpc 连接认证 token（留空则随机生成）
#   --dashboard            启用 Dashboard（webServer）
#   --dashboard-port <port> Dashboard 端口，默认 7500
#   --dashboard-user <str>  Dashboard 用户名，默认 admin
#   --dashboard-pass <str>  Dashboard 密码（留空则随机生成）
#   --report               启用心跳上报到 XFrp 管理后台（xfrpReport）
#   --report-url <url>      管理后台地址，如 https://xfrp.example.com
#   --report-name <str>     节点名称
#   --report-token <str>    节点上报 token（与后台节点一致）
#   --report-id <id>        节点 ID（与后台节点记录一致，用于心跳鉴权）
#   --public-node           标记为公共节点（心跳鉴权查 xfrp_public_nodes 表，
#                           使用 X-Public-Node-Token / X-Public-Node-Id 头）
#   --admin-api             启用 Admin API（供后台远程下发/回滚配置，需配合 --report 使用）
#   --admin-token <str>     Admin API 签名密钥（独立于 --report-token，留空则自动生成）
#   --admin-skew <sec>      Admin API 签名时间容差，默认 300 秒
#   --no-systemd            不安装 systemd 服务（仅解压 + 生成配置）
#   --uninstall             卸载 XFrp Server（停止服务、删除 systemd 单元，默认保留配置）
#   --purge                 配合 --uninstall 使用，同时删除安装目录及全部数据
#   --fresh                 覆盖安装时用全新配置（忽略现有 frps.toml），跳过方式选择
#   --inherit               保留现有 frps.toml 并更新 TLS，跳过方式选择
#   -y / --yes              全部使用默认值，不交互（覆盖方式默认沿用旧配置）
#   -h / --help             显示帮助
# =============================================================================

set -euo pipefail

# ---------------------------------------------------------------------------
# 常量与默认值
# ---------------------------------------------------------------------------
FRP_VERSION="${XFRP_VERSION:-0.70.1}"
DEFAULT_INSTALL_DIR="/usr/local/xfrp"
DEFAULT_BIND_PORT=7000
DEFAULT_DASHBOARD_PORT=7500
DEFAULT_DASHBOARD_USER="admin"

# 支持的架构（对应发布包文件名中的 suffix）
SUPPORTED_ARCHS="amd64 arm64 arm_hf arm mips64 mips64le mips mipsle riscv64 loong64"

# 颜色
if [ -t 1 ]; then
  RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; BLUE='\033[0;34m'; NC='\033[0m'
else
  RED=''; GREEN=''; YELLOW=''; BLUE=''; NC=''
fi

info() { printf "${BLUE}[信息]${NC} %s\n" "$*"; }
ok()   { printf "${GREEN}[成功]${NC} %s\n" "$*"; }
warn() { printf "${YELLOW}[警告]${NC} %s\n" "$*"; }
err()  { printf "${RED}[错误]${NC} %s\n" "$*"; }

usage() {
  cat <<'USAGE'
XFrp (xfrps) Linux 一键安装脚本

用法：
  curl -fsSL https://<domain>/install.sh | bash
  curl -fsSL https://<domain>/install.sh | bash -s -- --download-base https://<domain>/release

主要参数（均可交互补全）：
  --download-base <url>   发布包下载基础 URL（如 https://domain/release）
  --version <ver>         版本号，默认 0.70.1
  --package-sha256 <hex>  从可信渠道获取的发布包 SHA-256（可选，优先于 HTTPS 清单）
  --dashboard-bind <addr>  默认监听 127.0.0.1；配置 Dashboard TLS 时可监听外网
  --dashboard-tls-cert <path> / --dashboard-tls-key <path>
  --tls-cert <path> / --tls-key <path>  frp 传输服务端证书和私钥
  --tls-server-name <name>  frpc 使用的证书 DNS 名称或 IP（必填）
  --tls-ca <path>           私有 CA 证书，用于安装预检。同一 CA 需分发给 frpc
  --dashboard-url <url>    后台记录的 Dashboard URL，用于显示连通性检查目标
  --install-dir <path>    安装目录，默认 /usr/local/xfrp
  --bind-port <port>      frps 监听端口，默认 7000
  --token <str>           frpc 连接认证 token（留空则随机生成）
  --dashboard            启用 Dashboard（webServer）
  --dashboard-port <port> Dashboard 端口，默认 7500
  --dashboard-user <str>  Dashboard 用户名，默认 admin
  --dashboard-pass <str>  Dashboard 密码（留空则随机生成）
  --dashboard-token <str> Dashboard 免密访问 token（?token= 参数，留空则禁用）
  --report               启用心跳上报到 XFrp 管理后台（xfrpReport）
  --report-url <url>      管理后台地址，如 https://xfrp.example.com
  --report-name <str>     节点名称
  --report-token <str>    节点上报 token（与后台节点一致）
  --report-id <id>        节点 ID（与后台节点记录一致，用于心跳鉴权）
  --public-node           标记为公共节点（心跳鉴权查 xfrp_public_nodes 表）
  --admin-api             启用 Admin API（供后台远程下发/回滚配置，需配合 --report 使用）
  --admin-token <str>     Admin API 签名密钥（独立于 --report-token，留空则自动生成）
  --admin-skew <sec>      Admin API 签名时间容差，默认 300 秒
  --no-systemd            不安装 systemd 服务（仅解压 + 生成配置）
  --uninstall             卸载 XFrp Server（停止服务、删除 systemd 单元，默认保留配置）
  --purge                 配合 --uninstall 使用，同时删除安装目录及全部数据
  --fresh                 覆盖安装时用全新配置（忽略现有 frps.toml），跳过方式选择
  --inherit               保留现有 frps.toml 并更新 TLS，跳过方式选择
  -y / --yes              全部使用默认值，不交互（覆盖方式默认沿用旧配置）
  -h / --help             显示帮助
USAGE
}

# ---------------------------------------------------------------------------
# 运行时变量（会被参数 / 交互覆盖）
# ---------------------------------------------------------------------------
DOWNLOAD_BASE="${XFRP_DOWNLOAD_BASE:-}"
PACKAGE_SHA256="${XFRP_PACKAGE_SHA256:-}"
INSTALL_DIR="$DEFAULT_INSTALL_DIR"
BIND_PORT="$DEFAULT_BIND_PORT"
TOKEN=""
ENABLE_DASHBOARD=0
DASHBOARD_PORT="$DEFAULT_DASHBOARD_PORT"
DASHBOARD_USER="$DEFAULT_DASHBOARD_USER"
DASHBOARD_PASS=""
DASHBOARD_BIND=""
DASHBOARD_TLS_CERT=""
DASHBOARD_TLS_KEY=""
TRANSPORT_TLS_CERT=""
TRANSPORT_TLS_KEY=""
TRANSPORT_TLS_CA=""
TRANSPORT_TLS_NAME=""
DASHBOARD_URL=""
DASHBOARD_TOKEN=""
ENABLE_REPORT=0
REPORT_URL=""
REPORT_NAME=""
REPORT_TOKEN=""
REPORT_ID=""
# 节点类型：private=自营节点(查 xfrp_nodes) / public=公共节点(查 xfrp_public_nodes)
NODE_TYPE="private"
ENABLE_ADMIN_API=0
ADMIN_TOKEN=""
ADMIN_SKEW=300
INSTALL_SYSTEMD=1
ASSUME_YES=0
UNINSTALL=0
PURGE=0
OPT_FRESH=0
OPT_INHERIT=0
OVERWRITE_MODE=""

# ---------------------------------------------------------------------------
# 工具函数
# ---------------------------------------------------------------------------
detect_arch() {
  local machine
  machine="$(uname -m 2>/dev/null || echo "")"
  case "$machine" in
    x86_64|amd64)                 echo "amd64" ;;
    aarch64|arm64)                echo "arm64" ;;
    armv7l)                       echo "arm_hf" ;;
    armv6l|armv5l|armv5tel)       echo "arm" ;;
    mips64)                       echo "mips64" ;;
    mips64el)                     echo "mips64le" ;;
    mips)                         echo "mips" ;;
    mipsel)                       echo "mipsle" ;;
    riscv64)                      echo "riscv64" ;;
    loongarch64)                  echo "loong64" ;;
    *)                            echo "" ;;
  esac
}

detect_os() {
  if [ -r /etc/os-release ]; then
    # shellcheck disable=SC1091
    . /etc/os-release
    printf '%s' "${ID:-unknown}"
  else
    printf '%s' "unknown"
  fi
}

has_systemd() {
  [ -d /run/systemd/system ] && command -v systemctl >/dev/null 2>&1
}

random_token() {
  # 生成 32 位十六进制随机串，优先使用 openssl，回退到 /dev/urandom
  if command -v openssl >/dev/null 2>&1; then
    openssl rand -hex 16 2>/dev/null || cat /dev/urandom | tr -dc 'a-f0-9' | head -c 32
  else
    cat /dev/urandom 2>/dev/null | tr -dc 'a-f0-9' | head -c 32
  fi
}

# 从 stdin 读取一行，带默认值；非交互时直接返回默认值。
# 注意：curl | bash 管道执行时 stdin 被脚本内容占用，read 会误读脚本自身
# 内容（如把注释行 "# 6. 心跳上报" 读进来污染 dashboard-user），因此必须
# 检测 stdin 非终端（! -t 0）并跳过 read。
read_input() {
  local prompt="$1" default="$2"
  if [ "$ASSUME_YES" = "1" ] || [ ! -t 0 ]; then
    printf '%s\n' "$default"
    return
  fi
  if [ -n "$default" ]; then
    printf "${YELLOW}%s [%s]: ${NC}" "$prompt" "$default" >&2
  else
    printf "${YELLOW}%s: ${NC}" "$prompt" >&2
  fi
  IFS= read -r answer
  if [ -z "$answer" ]; then
    printf '%s\n' "$default"
  else
    printf '%s\n' "$answer"
  fi
}

# 是/否确认
read_yesno() {
  local prompt="$1" default="$2"
  local answer
  answer="$(read_input "$prompt" "$default")"
  case "$answer" in
    [Yy]|[Yy][Ee][Ss]|1) echo 1 ;;
    *) echo 0 ;;
  esac
}

# 读取 TOML 配置值，兼容两种语法：
#   点号语法（install.sh 生成）：auth.token = "secret"
#   表语法（frps 生成）：[auth] \n token = 'secret'
# type=str 返回字符串（去引号），type=num 返回整数。
# 找不到时返回空字符串，不触发 set -e / pipefail 退出。
cfg_val() {
  local path="$1" file="$2" type="$3"
  local escaped="${path//\./\\.}"
  local val=""
  if [ "$type" = "str" ]; then
    val="$(grep -E "^\s*${escaped}\s*=" "$file" 2>/dev/null | head -1 | sed -E "s/.*=\s*(\"([^\"]*)\"|'([^']*)'|([^[:space:]#\"']+)).*/\2\3\4/" || true)"
  else
    val="$(grep -E "^\s*${escaped}\s*=" "$file" 2>/dev/null | head -1 | sed -E "s/.*=\s*([0-9]+).*/\1/" || true)"
  fi
  if [ -n "$val" ]; then echo "$val"; return; fi
  local section="" key="$path"
  case "$path" in *.*) section="${path%.*}"; key="${path##*.}" ;; esac
  [ -z "$section" ] && return
  val="$(awk -v sec="$section" -v key="$key" -v vt="$type" '
    BEGIN { in_sec = 0 }
    /^\[/{ gsub(/^\[|\][[:space:]]*$/,""); gsub(/[[:space:]]/,""); in_sec = ($0 == sec) ? 1 : 0; next }
    in_sec {
      line = $0; sub(/^[[:space:]]+/,"",line)
      if (match(line, "^" key "[[:space:]]*=")) {
        v = line; sub(/^.*=[[:space:]]*/,"",v); sub(/[[:space:]]*$/,"",v)
        if (vt == "str") { sub(/^[\042\047]/,"",v); sub(/[\042\047]$/,"",v) }
        else { sub(/[^0-9-].*/,"",v) }
        print v; exit
      }
    }
  ' "$file" 2>/dev/null || true)"
  echo "$val"
}

# 检测 TOML 中是否存在某个配置段（点号前缀键 或 [section] 表头）
cfg_has_section() {
  local section="$1" file="$2"
  local escaped="${section//\./\\.}"
  grep -qE "^\s*${escaped}\." "$file" 2>/dev/null && return 0
  grep -qE "^\[${escaped}\]" "$file" 2>/dev/null && return 0
  return 1
}

# 读取 TOML 布尔值，兼容两种语法；值为 true 时返回 0
cfg_bool() {
  local val
  val="$(cfg_val "$1" "$2" str)"
  [ "$val" = "true" ]
}

# ---------------------------------------------------------------------------
# 检测已有安装：检查 frps 二进制或 systemd 服务单元是否存在
# ---------------------------------------------------------------------------
detect_existing_install() {
  if [ -f "${INSTALL_DIR}/frps" ] || [ -f /etc/systemd/system/xfrps.service ]; then
    return 0
  fi
  return 1
}

# 从已有 frps.toml 读取配置，作为覆盖安装时的默认值（仅填充未通过参数指定项）
# 兼容 install.sh 生成的点号语法与 frps 生成的表语法两种 TOML 写法
read_existing_config() {
  local conf="${INSTALL_DIR}/frps.toml"
  [ -f "$conf" ] || return 0

  local v

  if [ "$BIND_PORT" = "$DEFAULT_BIND_PORT" ]; then
    v="$(cfg_val bindPort "$conf" num)"
    [ -n "$v" ] && BIND_PORT="$v"
  fi

  if [ -z "$TOKEN" ]; then
    v="$(cfg_val auth.token "$conf" str)"
    [ -n "$v" ] && TOKEN="$v"
  fi

  if [ -z "$TRANSPORT_TLS_CERT" ] && [ -z "$TRANSPORT_TLS_KEY" ]; then
    TRANSPORT_TLS_CERT="$(cfg_val transport.tls.certFile "$conf" str || true)"
    TRANSPORT_TLS_KEY="$(cfg_val transport.tls.keyFile "$conf" str || true)"
  fi
  if cfg_has_section webServer "$conf"; then
    if [ -z "$DASHBOARD_TLS_CERT" ] && [ -z "$DASHBOARD_TLS_KEY" ]; then
      DASHBOARD_TLS_CERT="$(cfg_val webServer.tls.certFile "$conf" str || true)"
      DASHBOARD_TLS_KEY="$(cfg_val webServer.tls.keyFile "$conf" str || true)"
    fi
    if [ -z "$DASHBOARD_BIND" ] && [ -n "$DASHBOARD_TLS_CERT" ]; then
      DASHBOARD_BIND="$(cfg_val webServer.addr "$conf" str || true)"
    fi
    if [ "$ENABLE_DASHBOARD" = "0" ]; then ENABLE_DASHBOARD=1; fi
    if [ "$DASHBOARD_PORT" = "$DEFAULT_DASHBOARD_PORT" ]; then
      v="$(cfg_val webServer.port "$conf" num)"
      [ -n "$v" ] && DASHBOARD_PORT="$v"
    fi
    if [ "$DASHBOARD_USER" = "$DEFAULT_DASHBOARD_USER" ]; then
      v="$(cfg_val webServer.user "$conf" str)"
      [ -n "$v" ] && DASHBOARD_USER="$v"
    fi
    if [ -z "$DASHBOARD_PASS" ]; then
      v="$(cfg_val webServer.password "$conf" str)"
      [ -n "$v" ] && DASHBOARD_PASS="$v"
    fi
    if [ -z "$DASHBOARD_TOKEN" ]; then
      v="$(cfg_val webServer.token "$conf" str)"
      [ -n "$v" ] && DASHBOARD_TOKEN="$v"
    fi
  fi

  if cfg_bool xfrpReport.enable "$conf"; then
    if [ "$ENABLE_REPORT" = "0" ]; then ENABLE_REPORT=1; fi
    if [ -z "$REPORT_URL" ]; then
      v="$(cfg_val xfrpReport.apiBaseURL "$conf" str)"
      [ -n "$v" ] && REPORT_URL="$v"
    fi
    if [ -z "$REPORT_NAME" ]; then
      v="$(cfg_val xfrpReport.nodeName "$conf" str)"
      [ -n "$v" ] && REPORT_NAME="$v"
    fi
    if [ -z "$REPORT_TOKEN" ]; then
      v="$(cfg_val xfrpReport.nodeToken "$conf" str)"
      [ -n "$v" ] && REPORT_TOKEN="$v"
    fi
    if [ -z "$REPORT_ID" ]; then
      v="$(cfg_val xfrpReport.nodeId "$conf" num)"
      [ -n "$v" ] && REPORT_ID="$v"
    fi
    # 读取节点类型（覆盖安装时从现有配置恢复）
    v="$(cfg_val xfrpReport.nodeType "$conf" str)"
    [ -n "$v" ] && NODE_TYPE="$v"
  fi

  if cfg_bool adminAPI.enable "$conf"; then
    if [ "$ENABLE_ADMIN_API" = "0" ]; then ENABLE_ADMIN_API=1; fi
    if [ -z "$ADMIN_TOKEN" ]; then
      v="$(cfg_val adminAPI.nodeToken "$conf" str)"
      [ -n "$v" ] && ADMIN_TOKEN="$v"
    fi
  fi

  info "已从现有配置读取参数作为默认值"
}

# 已安装时的交互菜单：覆盖安装 / 卸载安装 / 放弃安装
existing_install_menu() {
  echo ""
  warn "检测到 XFrp 已安装（安装目录：${INSTALL_DIR}）"

  if [ -f "${INSTALL_DIR}/frps.toml" ]; then
    local port
    port="$(cfg_val bindPort "${INSTALL_DIR}/frps.toml" num)"
    [ -n "$port" ] && info "当前监听端口：${port}"
  fi
  if has_systemd; then
    if systemctl is-active xfrps >/dev/null 2>&1; then
      info "服务状态：运行中"
    else
      info "服务状态：未运行"
    fi
  fi
  echo ""

  if [ "$ASSUME_YES" = "1" ] || [ ! -t 0 ]; then
    info "非交互模式，默认选择：覆盖安装（如需卸载请追加 --uninstall 参数）"
    return 0
  fi

  while true; do
    printf "${YELLOW}请选择操作：${NC}\n"
    printf "  [1] 覆盖安装（下一步选择 全新 / 沿用旧配置）\n"
    printf "  [2] 卸载安装（停止服务并清理）\n"
    printf "  [3] 放弃安装（不做任何操作）\n"
    printf "${YELLOW}请输入选项 [1/2/3]（默认 1）：${NC}" >&2
    local choice
    IFS= read -r choice
    case "$choice" in
      1|"")
        return 0
        ;;
      2)
        uninstall_xfrps
        ;;
      3)
        info "已取消，不做任何操作"
        exit 0
        ;;
      *)
        warn "无效选项，请重新输入"
        ;;
    esac
  done
}

# 覆盖安装方式选择：全新安装 / 沿用旧配置安装。
# 优先级：--fresh / --inherit 参数 > -y 默认(沿用旧配置) > 强制 /dev/tty 手动选择。
# curl|bash 管道模式下 stdin 被占用，必须从 /dev/tty 读取才能交互。
prompt_overwrite_mode() {
  if [ "$OPT_FRESH" = "1" ]; then
    OVERWRITE_MODE="fresh"
    info "覆盖方式（--fresh）：全新安装，忽略现有 frps.toml"
    return
  fi
  if [ "$OPT_INHERIT" = "1" ]; then
    OVERWRITE_MODE="inherit"
    info "覆盖方式（--inherit）：沿用现有 frps.toml 参数"
    return
  fi
  if [ "$ASSUME_YES" = "1" ]; then
    OVERWRITE_MODE="inherit"
    info "覆盖方式（-y 默认）：沿用现有 frps.toml 参数"
    return
  fi

  # 打开交互输入设备并保持（真实环境为 /dev/tty），循环内顺序读取。
  # 打开失败说明环境无法交互，必须由 --fresh / --inherit 显式指定。
  if ! exec 3< /dev/tty 2>/dev/null; then
    err "覆盖安装需要手动选择安装方式，但当前环境无法交互（无法打开 /dev/tty）。"
    err "请通过 --fresh（全新安装，忽略现有配置）或 --inherit（沿用现有配置）参数指定。"
    exit 1
  fi

  echo ""
  while true; do
    printf "${YELLOW}请选择覆盖安装方式：${NC}\n"
    printf "  [1] 全新安装（忽略现有 frps.toml，使用传入参数与默认值）\n"
    printf "  [2] 沿用旧配置安装（从现有 frps.toml 读取参数作为默认值）\n"
    printf "${YELLOW}请输入选项 [1/2]：${NC}" >&2
    local choice
    if ! IFS= read -r choice <&3; then
      err "无法从 /dev/tty 读取输入，请使用 --fresh 或 --inherit 参数指定覆盖方式"
      exit 1
    fi
    case "$choice" in
      1) OVERWRITE_MODE="fresh"; break ;;
      2) OVERWRITE_MODE="inherit"; break ;;
      *) warn "无效选项，请重新输入" ;;
    esac
  done
  exec 3<&-
  echo ""
  if [ "$OVERWRITE_MODE" = "fresh" ]; then
    info "已选择：全新安装（忽略现有配置，使用传入参数与默认值）"
  else
    info "已选择：沿用旧配置安装（从现有 frps.toml 读取参数作为默认值）"
  fi
}

# ---------------------------------------------------------------------------
# 卸载：上报 offline -> 停止服务 -> 删除 systemd 单元 -> 按需删除安装目录
# ---------------------------------------------------------------------------
uninstall_xfrps() {
  info "开始卸载 XFrp Server (xfrps)..."

  CONF_FILE="${INSTALL_DIR}/frps.toml"

  # 0. 从现有配置读取心跳上报参数，在停止服务前通知后台下线
  if [ -f "$CONF_FILE" ]; then
    RPT_URL="$(cfg_val xfrpReport.apiBaseURL "$CONF_FILE" str)"
    RPT_TOKEN="$(cfg_val xfrpReport.nodeToken "$CONF_FILE" str)"
    RPT_ID="$(cfg_val xfrpReport.nodeId "$CONF_FILE" num)"
    RPT_TYPE="$(cfg_val xfrpReport.nodeType "$CONF_FILE" str)"
    [ -z "$RPT_TYPE" ] && RPT_TYPE="private"

    if [ -n "$RPT_URL" ] && [ -n "$RPT_TOKEN" ] && [ -n "$RPT_ID" ]; then
      # 按节点类型选择鉴权头：公共节点用 X-Public-Node-*，自营节点用 X-Node-*
      if [ "$RPT_TYPE" = "public" ]; then
        AUTH_TOKEN_HDR="X-Public-Node-Token"
        AUTH_ID_HDR="X-Public-Node-Id"
      else
        AUTH_TOKEN_HDR="X-Node-Token"
        AUTH_ID_HDR="X-Node-Id"
      fi
      info "通知后台节点下线（${RPT_TYPE}）：${RPT_URL}/api/nodes/offline"
      if command -v curl >/dev/null 2>&1; then
        curl -fsS -X POST "${RPT_URL%/}/api/nodes/offline" \
          -H "Content-Type: application/json" \
          -H "${AUTH_TOKEN_HDR}: ${RPT_TOKEN}" \
          -H "${AUTH_ID_HDR}: ${RPT_ID}" \
          -d '{"reason":"uninstall"}' >/dev/null 2>&1 || warn "离线上报失败，后台可能残留节点记录"
      elif command -v wget >/dev/null 2>&1; then
        wget -qO- --post-data='{"reason":"uninstall"}' \
          --header="Content-Type: application/json" \
          --header="${AUTH_TOKEN_HDR}: ${RPT_TOKEN}" \
          --header="${AUTH_ID_HDR}: ${RPT_ID}" \
          "${RPT_URL%/}/api/nodes/offline" >/dev/null 2>&1 || warn "离线上报失败，后台可能残留节点记录"
      fi
    else
      info "未检测到心跳上报配置，跳过离线上报"
    fi
  fi

  # 1. 停止并禁用 systemd 服务，删除单元文件
  if [ -f /etc/systemd/system/xfrps.service ]; then
    info "停止并禁用 systemd 服务 xfrps"
    systemctl disable xfrps >/dev/null 2>&1 || true
    systemctl stop xfrps >/dev/null 2>&1 || true
    rm -f /etc/systemd/system/xfrps.service
    systemctl daemon-reload
    systemctl reset-failed xfrps >/dev/null 2>&1 || true
  else
    info "未发现 systemd 服务单元，跳过服务清理"
  fi

  # 2. 清理 pid 文件
  rm -f "${INSTALL_DIR}/frps.pid"

  # 3. 删除安装目录（默认保留，--purge 或交互确认后删除）
  if [ -d "$INSTALL_DIR" ]; then
    if [ "$PURGE" = "1" ]; then
      rm -rf "$INSTALL_DIR"
      ok "已删除安装目录 ${INSTALL_DIR}"
    else
      if [ "$(read_yesno "是否同时删除安装目录 ${INSTALL_DIR}？（配置将一并删除）[y/N]" "N")" = "1" ]; then
        rm -rf "$INSTALL_DIR"
        ok "已删除安装目录 ${INSTALL_DIR}"
      else
        info "已保留安装目录 ${INSTALL_DIR}（如需彻底删除请执行：install.sh --uninstall --purge）"
      fi
    fi
  fi

  ok "卸载完成"
  exit 0
}

# ---------------------------------------------------------------------------
# 参数解析
# ---------------------------------------------------------------------------
while [ $# -gt 0 ]; do
  case "$1" in
    --download-base) DOWNLOAD_BASE="$2"; shift 2 ;;
    --version)       FRP_VERSION="$2"; shift 2 ;;
    --package-sha256) PACKAGE_SHA256="$2"; shift 2 ;;
    --install-dir)   INSTALL_DIR="$2"; shift 2 ;;
    --bind-port)     BIND_PORT="$2"; shift 2 ;;
    --token)         TOKEN="$2"; shift 2 ;;
    --dashboard)     ENABLE_DASHBOARD=1; shift ;;
    --dashboard-port) DASHBOARD_PORT="$2"; shift 2 ;;
    --dashboard-user) DASHBOARD_USER="$2"; shift 2 ;;
    --dashboard-pass) DASHBOARD_PASS="$2"; shift 2 ;;
    --dashboard-bind) DASHBOARD_BIND="$2"; shift 2 ;;
    --dashboard-tls-cert) DASHBOARD_TLS_CERT="$2"; shift 2 ;;
    --dashboard-tls-key) DASHBOARD_TLS_KEY="$2"; shift 2 ;;
    --tls-cert) TRANSPORT_TLS_CERT="$2"; shift 2 ;;
    --tls-key) TRANSPORT_TLS_KEY="$2"; shift 2 ;;
    --tls-ca) TRANSPORT_TLS_CA="$2"; shift 2 ;;
    --tls-server-name) TRANSPORT_TLS_NAME="$2"; shift 2 ;;
    --dashboard-url) DASHBOARD_URL="$2"; shift 2 ;;
    --dashboard-token) DASHBOARD_TOKEN="$2"; shift 2 ;;
    --report)        ENABLE_REPORT=1; shift ;;
    --report-url)    REPORT_URL="$2"; shift 2 ;;
    --report-name)   REPORT_NAME="$2"; shift 2 ;;
    --report-token)  REPORT_TOKEN="$2"; shift 2 ;;
    --report-id)     REPORT_ID="$2"; shift 2 ;;
    --public-node)   NODE_TYPE="public"; shift ;;
    --admin-api)     ENABLE_ADMIN_API=1; shift ;;
    --admin-token)   ADMIN_TOKEN="$2"; shift 2 ;;
    --admin-skew)    ADMIN_SKEW="$2"; shift 2 ;;
    --no-systemd)    INSTALL_SYSTEMD=0; shift ;;
    --uninstall|--remove) UNINSTALL=1; shift ;;
    --purge)         PURGE=1; shift ;;
    --fresh)         OPT_FRESH=1; shift ;;
    --inherit)       OPT_INHERIT=1; shift ;;
    -y|--yes)        ASSUME_YES=1; shift ;;
    -h|--help)       usage; exit 0 ;;
    *) warn "忽略未知参数：$1"; shift ;;
  esac
done

if [ "$OPT_FRESH" = "1" ] && [ "$OPT_INHERIT" = "1" ]; then
  err "--fresh 与 --inherit 互斥，请二选一"
  exit 1
fi

# ---------------------------------------------------------------------------
# 前置检查
# ---------------------------------------------------------------------------
ARCH="$(detect_arch)"
if [ -z "$ARCH" ]; then
  err "无法识别当前 CPU 架构：$(uname -m)"
  err "支持的架构：$SUPPORTED_ARCHS"
  exit 1
fi

OS_ID="$(detect_os)"

if [ "$(id -u)" -ne 0 ]; then
  err "请使用 root 权限运行本脚本（sudo bash install.sh）"
  exit 1
fi

# 卸载模式：不再执行安装流程
if [ "$UNINSTALL" = "1" ]; then
  uninstall_xfrps
fi

if [ "$INSTALL_SYSTEMD" = "1" ] && ! has_systemd; then
  warn "未检测到 systemd，将跳过服务安装，仅解压并生成配置"
  INSTALL_SYSTEMD=0
fi

# 依赖检查
if ! command -v tar >/dev/null 2>&1; then
  err "缺少 tar 命令，请先安装"
  exit 1
fi
if command -v curl >/dev/null 2>&1; then
  DL_CMD="curl"
elif command -v wget >/dev/null 2>&1; then
  DL_CMD="wget"
else
  err "缺少 curl 或 wget，请先安装其一"
  exit 1
fi

info "检测到系统：${OS_ID}，架构：${ARCH}"

# ---------------------------------------------------------------------------
# 检测已有安装：已安装则提示选择 覆盖/卸载/放弃，并选择覆盖方式
# ---------------------------------------------------------------------------
if detect_existing_install; then
  existing_install_menu
  prompt_overwrite_mode
  if [ "$OVERWRITE_MODE" = "inherit" ]; then
    read_existing_config
  else
    info "全新安装：忽略现有 frps.toml，使用传入参数与默认值"
  fi
fi

# ---------------------------------------------------------------------------
# 交互式参数收集（仅在未通过命令行参数指定时提示）
# ---------------------------------------------------------------------------
# 1. 下载基础 URL（必填）
while [ -z "$DOWNLOAD_BASE" ]; do
  DOWNLOAD_BASE="$(read_input "发布包下载基础 URL（例如 https://domain/release）" "")"
  if [ -z "$DOWNLOAD_BASE" ]; then
    if [ "$ASSUME_YES" = "1" ]; then
      err "未指定 --download-base 且无默认值，无法继续"
      exit 1
    fi
    # 非交互终端（curl|bash 管道）下 read_input 恒返回空值，
    # 必须退出以避免 while 永真死循环（与下方 REPORT_* 循环一致）
    [ -t 0 ] || { err "未指定 --download-base 且无交互终端，无法继续"; exit 1; }
    err "下载地址不能为空"
  fi
done
DOWNLOAD_BASE="${DOWNLOAD_BASE%/}"

# 2. 安装目录
INSTALL_DIR="$(read_input "安装目录" "$INSTALL_DIR")"

# 3. bindPort
BIND_PORT="$(read_input "frps 监听端口" "$BIND_PORT")"

# 4. auth token
if [ -z "$TOKEN" ]; then
  TOKEN="$(read_input "认证 token（留空自动生成）" "$(random_token)")"
fi

# 5. Dashboard
if [ "$ENABLE_DASHBOARD" = "0" ]; then
  ENABLE_DASHBOARD="$(read_yesno "是否启用 Dashboard（web 控制台）？[y/N]" "N")"
fi
if [ "$ENABLE_DASHBOARD" = "1" ]; then
  DASHBOARD_PORT="$(read_input "  Dashboard 端口" "$DASHBOARD_PORT")"
  DASHBOARD_USER="$(read_input "  Dashboard 用户名" "$DASHBOARD_USER")"
  if [ -z "$DASHBOARD_PASS" ]; then
    DASHBOARD_PASS="$(read_input "  Dashboard 密码（留空自动生成）" "$(random_token)")"
  fi
fi

# 6. 心跳上报
if [ "$ENABLE_REPORT" = "0" ]; then
  ENABLE_REPORT="$(read_yesno "是否启用心跳上报到 XFrp 管理后台？[y/N]" "N")"
fi
if [ "$ENABLE_REPORT" = "1" ]; then
  # 未通过 --public-node 指定时交互选择节点类型
  if [ "$NODE_TYPE" = "private" ] && [ "$ASSUME_YES" != "1" ] && [ -t 0 ]; then
    NodeTypeChoice="$(read_input "  节点类型 [1=自营节点 2=公共节点]" "1")"
    case "$NodeTypeChoice" in
      2) NODE_TYPE="public" ;;
      *) NODE_TYPE="private" ;;
    esac
  fi
  while [ -z "$REPORT_URL" ]; do
    REPORT_URL="$(read_input "  管理后台地址（如 https://xfrp.example.com）" "")"
    [ -t 0 ] || { err "未指定 --report-url 且无交互终端，无法继续"; exit 1; }
  done
  while [ -z "$REPORT_NAME" ]; do
    REPORT_NAME="$(read_input "  节点名称（需与后台一致）" "")"
    [ -t 0 ] || { err "未指定 --report-name 且无交互终端，无法继续"; exit 1; }
  done
  while [ -z "$REPORT_TOKEN" ]; do
    REPORT_TOKEN="$(read_input "  节点上报 token" "")"
    [ -t 0 ] || { err "未指定 --report-token 且无交互终端，无法继续"; exit 1; }
  done
  while [ -z "$REPORT_ID" ]; do
    if [ "$NODE_TYPE" = "public" ]; then
      REPORT_ID="$(read_input "  公共节点 ID（后台公共节点列表中的 ID）" "")"
    else
      REPORT_ID="$(read_input "  节点 ID（与后台节点记录一致，用于心跳鉴权）" "")"
    fi
    [ -t 0 ] || { err "未指定 --report-id 且无交互终端，无法继续"; exit 1; }
  done
fi

# 缺口5：心跳上报启用但节点 ID 为空时，心跳会被后台 401 拒绝，必须前置校验
if [ "$ENABLE_REPORT" = "1" ] && [ -z "$REPORT_ID" ]; then
  err "已启用心跳上报但未提供 --report-id，后台心跳鉴权将返回 401"
  err "请在后台获取节点 ID 后追加 --report-id <id> 参数"
  exit 1
fi

# 7. Admin API（供后台远程下发/回滚配置，依赖心跳上报鉴权体系）
if [ "$ENABLE_REPORT" = "1" ] && [ "$ENABLE_ADMIN_API" = "0" ]; then
  ENABLE_ADMIN_API="$(read_yesno "是否启用 Admin API（允许后台远程下发配置）？[Y/n]" "Y")"
fi
if [ "$ENABLE_ADMIN_API" = "1" ]; then
  if [ -z "$ADMIN_TOKEN" ]; then
    # 交互模式下提示用户输入独立的 Admin API 签名密钥
    ADMIN_TOKEN="$(read_input "  Admin API 签名密钥（独立于上报 token，留空则自动生成）" "$(random_token)")"
  fi
fi

# Use the terminal for certificate prompts even when the script is piped to bash.
read_tls_input() {
  local value=""
  local tty_fd
  if [ "$ASSUME_YES" != "1" ] && { exec {tty_fd}</dev/tty; } 2>/dev/null; then
    printf '%s: ' "$1" >&2
    IFS= read -r value <&"$tty_fd" || true
    exec {tty_fd}<&-
    printf '%s' "$value"
  fi
}

if [ -z "$TRANSPORT_TLS_CERT" ]; then
  TRANSPORT_TLS_CERT="$(read_tls_input 'frps TLS fullchain PEM（绝对路径）')"
fi
if [ -z "$TRANSPORT_TLS_KEY" ]; then
  TRANSPORT_TLS_KEY="$(read_tls_input 'frps TLS 私钥 PEM（绝对路径）')"
fi
if [ -z "$TRANSPORT_TLS_NAME" ]; then
  TRANSPORT_TLS_NAME="$(read_tls_input '证书 SAN 中的节点域名或 IP')"
fi
if [[ -z "$TRANSPORT_TLS_CERT" || -z "$TRANSPORT_TLS_KEY" || -z "$TRANSPORT_TLS_NAME" ]]; then
  err "必须提供 --tls-cert、--tls-key 和 --tls-server-name，或在终端输入对应值"
  exit 1
fi
if ! command -v openssl >/dev/null 2>&1; then
  err "缺少 openssl，无法验证 TLS 证书"
  exit 1
fi

validate_key_pair() {
  if [[ -z "$1" && -z "$2" ]]; then return; fi
  local cert_key private_key
  if [[ "$1" != /* || "$2" != /* || ! -r "$1" || ! -r "$2" ]] ||
     ! cert_key="$(openssl x509 -in "$1" -noout -pubkey)" ||
     ! private_key="$(openssl pkey -in "$2" -passin pass: -pubout)" ||
     [[ "$cert_key" != "$private_key" ]]; then
    err "TLS 证书与私钥须为可读、配对的绝对路径，私钥须可由 frps 无交互读取"
    exit 1
  fi
  if ! openssl x509 -in "$1" -noout -checkend 0 >/dev/null; then
    err "TLS 证书已过期"
    exit 1
  fi
}

validate_key_pair "$DASHBOARD_TLS_CERT" "$DASHBOARD_TLS_KEY"
validate_key_pair "$TRANSPORT_TLS_CERT" "$TRANSPORT_TLS_KEY"
if [[ "$TRANSPORT_TLS_NAME" == *:* || "$TRANSPORT_TLS_NAME" =~ ^[0-9]+(\.[0-9]+){3}$ ]]; then
  name_check=(-verify_ip "$TRANSPORT_TLS_NAME")
else
  name_check=(-verify_hostname "$TRANSPORT_TLS_NAME")
  if ! openssl x509 -in "$TRANSPORT_TLS_CERT" -noout -ext subjectAltName | grep -q 'DNS:'; then
    err "frps 传输证书必须包含 DNS subjectAltName"
    exit 1
  fi
fi
ca_check=()
if [ -n "$TRANSPORT_TLS_CA" ]; then
  if [[ "$TRANSPORT_TLS_CA" != /* || ! -r "$TRANSPORT_TLS_CA" ]]; then
    err "--tls-ca 必须是可读的绝对路径"
    exit 1
  fi
  ca_check=(-CAfile "$TRANSPORT_TLS_CA" -no-CApath)
fi
if ! openssl verify -purpose sslserver "${name_check[@]}" "${ca_check[@]}" \
    -untrusted "$TRANSPORT_TLS_CERT" "$TRANSPORT_TLS_CERT" >/dev/null; then
  err "frps 传输证书链或 SAN 校验失败，请检查 fullchain、节点名和私有 CA"
  exit 1
fi

if [ -z "$DASHBOARD_BIND" ]; then
  DASHBOARD_BIND="127.0.0.1"
  if [ -n "$DASHBOARD_TLS_CERT" ]; then
    DASHBOARD_BIND="0.0.0.0"
  fi
fi
if [[ "$ENABLE_DASHBOARD" == 1 && -z "$DASHBOARD_TLS_CERT" &&
      "$DASHBOARD_BIND" != 127.0.0.1 && "$DASHBOARD_BIND" != ::1 && "$DASHBOARD_BIND" != localhost ]]; then
  err "非回环 Dashboard 需要 TLS 证书"
  exit 1
fi

toml_string() {
  local value="$2"
  value=${value//\\/\\\\}
  value=${value//\"/\\\"}
  value=${value//$'\r'/\\r}
  value=${value//$'\n'/\\n}
  value=${value//$'\t'/\\t}
  printf '%s = "%s"\n' "$1" "$value"
}

# ---------------------------------------------------------------------------
# 下载并解压
# ---------------------------------------------------------------------------
if [[ ! "$FRP_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+([.-][A-Za-z0-9.-]+)?$ ]]; then
  err "版本号格式不正确"
  exit 1
fi
if [[ "$DOWNLOAD_BASE" != https://* ]]; then
  err "发布包下载地址必须使用 HTTPS"
  exit 1
fi
if ! command -v sha256sum >/dev/null 2>&1; then
  err "缺少 sha256sum 命令"
  exit 1
fi

PKG_NAME="frp_${FRP_VERSION}_linux_${ARCH}"
PKG_FILE="${PKG_NAME}.tar.gz"
PKG_URL="${DOWNLOAD_BASE}/${PKG_FILE}"
TMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TMP_DIR"' EXIT

download_https() {
  if [ "$DL_CMD" = "curl" ]; then
    curl -fLsS --proto '=https' --proto-redir '=https' --retry 3 -o "$1" -- "$2"
  else
    wget --https-only --max-redirect=0 -O "$1" -- "$2"
  fi
}

if [ -z "$PACKAGE_SHA256" ]; then
  if download_https "$TMP_DIR/checksums" "${PKG_URL}.sha256" ||
     download_https "$TMP_DIR/checksums" "${DOWNLOAD_BASE}/frp_sha256_checksums.txt"; then
    PACKAGE_SHA256="$(awk -v name="$PKG_FILE" '$2 == name || $2 == "*" name { print $1; exit }' "$TMP_DIR/checksums")"
  fi
fi
if [[ ! "$PACKAGE_SHA256" =~ ^[A-Fa-f0-9]{64}$ ]]; then
  err "找不到有效的包校验值，请发布 SHA-256 清单或通过 --package-sha256 指定可信校验值"
  exit 1
fi

info "下载 ${PKG_URL}"
if ! download_https "$TMP_DIR/$PKG_FILE" "$PKG_URL"; then
  err "下载失败，请检查发布地址"
  exit 1
fi
if ! (cd "$TMP_DIR" && printf '%s  %s\n' "$PACKAGE_SHA256" "$PKG_FILE" | sha256sum --check --status); then
  err "发布包校验失败，已保留原安装"
  exit 1
fi

# Only copy the expected binaries out of the archive, without extracting paths or links.
for executable in frps frpc; do
  if ! tar -xOzf "$TMP_DIR/$PKG_FILE" -- "${PKG_NAME}/$executable" > "$TMP_DIR/$executable" ||
     [ ! -s "$TMP_DIR/$executable" ]; then
    err "发布包缺少有效的 $executable"
    exit 1
  fi
done

chmod 0755 "$TMP_DIR/frps" "$TMP_DIR/frpc"

# ---------------------------------------------------------------------------
# 生成配置
# ---------------------------------------------------------------------------
CONF_FILE="${INSTALL_DIR}/frps.toml"
CONF_TEMP="$TMP_DIR/frps.toml"
umask 077
info "生成配置 ${CONF_FILE}"

{
  echo "bindAddr = \"0.0.0.0\""
  echo "bindPort = ${BIND_PORT}"
  echo ""
  echo "auth.method = \"token\""
  toml_string auth.token "$TOKEN"
  echo ""
  # 与后台 ConfigCompiler::defaultServerConfig() 对齐，避免安装后与后台默认值漂移
  echo "transport.tcpMux = true"
  echo "transport.tcpMuxKeepaliveInterval = 30"
  echo "transport.tcpKeepalive = 7200"
  echo "transport.maxPoolCount = 5"
  echo "transport.heartbeatTimeout = -1"
  if [ -n "$TRANSPORT_TLS_CERT" ]; then
    echo "transport.tls.force = true"
    toml_string transport.tls.certFile "$TRANSPORT_TLS_CERT"
    toml_string transport.tls.keyFile "$TRANSPORT_TLS_KEY"
  fi
  echo ""
  if [ "$ENABLE_DASHBOARD" = "1" ]; then
    toml_string webServer.addr "$DASHBOARD_BIND"
    if [ -n "$DASHBOARD_TLS_CERT" ]; then
      toml_string webServer.tls.certFile "$DASHBOARD_TLS_CERT"
      toml_string webServer.tls.keyFile "$DASHBOARD_TLS_KEY"
    fi
    echo "webServer.port = ${DASHBOARD_PORT}"
    toml_string webServer.user "$DASHBOARD_USER"
    toml_string webServer.password "$DASHBOARD_PASS"
    if [ -n "$DASHBOARD_TOKEN" ]; then
      toml_string webServer.token "$DASHBOARD_TOKEN"
    fi
    echo ""
  fi
  echo "log.to = \"console\""
  echo "log.level = \"info\""
  echo "log.maxDays = 3"
  echo ""
  echo "pidFile = \"${INSTALL_DIR}/frps.pid\""
  echo ""
  if [ "$ENABLE_REPORT" = "1" ]; then
    echo "xfrpReport.enable = true"
    toml_string xfrpReport.apiBaseURL "${REPORT_URL%/}"
    toml_string xfrpReport.nodeName "$REPORT_NAME"
    toml_string xfrpReport.nodeToken "$REPORT_TOKEN"
    echo "xfrpReport.intervalSeconds = 30"
    if [ -n "$REPORT_ID" ]; then
      echo "xfrpReport.nodeId = ${REPORT_ID}"
    fi
    # 节点类型：private=自营节点 / public=公共节点
    # frps 据此选择心跳鉴权头（X-Node-Token/X-Node-Id 或 X-Public-Node-Token/X-Public-Node-Id）
    toml_string xfrpReport.nodeType "$NODE_TYPE"
    echo ""
  fi
  if [ "$ENABLE_ADMIN_API" = "1" ]; then
    # Admin API 使用独立的签名密钥。
    echo "adminAPI.enable = true"
    toml_string adminAPI.nodeToken "$ADMIN_TOKEN"
    echo "adminAPI.maxSkewSeconds = ${ADMIN_SKEW}"
  fi
} > "$CONF_TEMP"
if [[ "$OVERWRITE_MODE" == inherit && -f "$CONF_FILE" ]]; then
  upgrade_flags=(--tls-cert "$TRANSPORT_TLS_CERT" --tls-key "$TRANSPORT_TLS_KEY")
  if [ -n "$DASHBOARD_TLS_CERT" ]; then
    upgrade_flags+=(--dashboard-cert "$DASHBOARD_TLS_CERT" --dashboard-key "$DASHBOARD_TLS_KEY")
    upgrade_flags+=(--dashboard-bind "$DASHBOARD_BIND")
  fi
  "$TMP_DIR/frps" prepare-upgrade -c "$CONF_FILE" --output "$CONF_TEMP" "${upgrade_flags[@]}"
fi
if ! "$TMP_DIR/frps" verify -c "$CONF_TEMP"; then
  err "新配置校验失败，已保留原安装"
  exit 1
fi

info "安装到 ${INSTALL_DIR}"
mkdir -p "$INSTALL_DIR"
STAGE_DIR="$(mktemp -d "$INSTALL_DIR/.upgrade.XXXXXX")"
trap 'rm -rf -- "$TMP_DIR" "$STAGE_DIR"' EXIT
for file in frps frpc frps.toml; do
  if [ -f "$INSTALL_DIR/$file" ]; then
    cp -p -- "$INSTALL_DIR/$file" "$TMP_DIR/old-$file"
  fi
done
install_file() {
  local staged
  staged="$(mktemp "$INSTALL_DIR/.$2.XXXXXX")"
  install -m "$3" "$1" "$staged"
  mv -fT -- "$staged" "$INSTALL_DIR/$2"
}
install -m 0755 "$TMP_DIR/frps" "$TMP_DIR/frpc" "$STAGE_DIR/"
install -m 0600 "$CONF_TEMP" "$STAGE_DIR/frps.toml"
for file in frps frpc frps.toml; do
  mv -fT -- "$STAGE_DIR/$file" "$INSTALL_DIR/$file"
done

# ---------------------------------------------------------------------------
# 安装 systemd 服务
# ---------------------------------------------------------------------------
if [ "$INSTALL_SYSTEMD" = "1" ]; then
  UNIT_FILE="/etc/systemd/system/xfrps.service"
  if [ -f "$UNIT_FILE" ]; then cp -p -- "$UNIT_FILE" "$TMP_DIR/old-unit"; fi
  info "写入 systemd 服务 ${UNIT_FILE}"
  cat > "$UNIT_FILE" <<EOF
[Unit]
Description=XFrp Server (xfrps)
After=network.target

[Service]
Type=simple
WorkingDirectory=${INSTALL_DIR}
ExecStartPre=-/bin/rm -f ${INSTALL_DIR}/frps.pid
ExecStart=${INSTALL_DIR}/frps -c ${INSTALL_DIR}/frps.toml
Restart=on-failure
RestartSec=5s
LimitNOFILE=1048576

[Install]
WantedBy=multi-user.target
EOF
  systemctl daemon-reload
  if ! systemctl restart xfrps || ! { sleep 2; systemctl is-active --quiet xfrps; }; then
    systemctl stop xfrps || true
    for file in frps frpc frps.toml; do
      if [ -f "$TMP_DIR/old-$file" ]; then
        mode=0755
        [ "$file" != frps.toml ] || mode=0600
        install_file "$TMP_DIR/old-$file" "$file" "$mode"
      else
        rm -f -- "$INSTALL_DIR/$file"
      fi
    done
    if [ -f "$TMP_DIR/old-unit" ]; then
      cp -p -- "$TMP_DIR/old-unit" "$UNIT_FILE"
      systemctl daemon-reload
      systemctl start xfrps || warn "恢复旧服务失败，请检查 journalctl -u xfrps"
    else
      rm -f -- "$UNIT_FILE"
      systemctl daemon-reload
    fi
    err "新服务启动失败，已恢复安装前文件"
    exit 1
  fi
  systemctl enable xfrps >/dev/null 2>&1 || true
  ok "服务已安装并启动"
  info "常用命令："
  info "  systemctl status xfrps   查看状态"
  info "  systemctl restart xfrps  重启"
  info "  journalctl -u xfrps -f   查看日志"
else
  ok "已完成解压与配置（未安装 systemd 服务）"
  info "手动启动：${INSTALL_DIR}/frps -c ${CONF_FILE}"
fi

# ---------------------------------------------------------------------------
# 从后台验证到 Dashboard 的实际路由和认证。
if [[ "$ENABLE_DASHBOARD" == 1 && "$ENABLE_REPORT" == 1 ]]; then
  if [[ "$INSTALL_SYSTEMD" == 1 && "$REPORT_URL" == https://* ]] && command -v curl >/dev/null 2>&1; then
    auth_prefix=X-Node
    [ "$NODE_TYPE" != public ] || auth_prefix=X-Public-Node
    if curl -fsS --proto '=https' --max-time 15 -o /dev/null \
      -H "$auth_prefix-Token: $REPORT_TOKEN" -H "$auth_prefix-Id: $REPORT_ID" \
      -- "${REPORT_URL%/}/api/nodes/check-dashboard"; then
      ok "后台已验证 Dashboard 连通和鉴权"
    else
      warn "后台未能验证 Dashboard，请核对 api_base_url、证书、监听地址和凭据后从后台重新检查"
    fi
  else
    warn "启动服务后请在管理后台检查 Dashboard 连通性：${DASHBOARD_URL:-api_base_url}"
  fi
fi
if [ -n "$TRANSPORT_TLS_CA" ]; then
  info "请将该 CA 的公有证书通过可信渠道交给 frpc 用户，填写 transport.tls.trustedCaFile"
fi

# 汇总
# ---------------------------------------------------------------------------
ok "安装完成"
info "架构：${ARCH}，版本：${FRP_VERSION}"
info "监听端口：${BIND_PORT}"
if [ "$ENABLE_DASHBOARD" = "1" ]; then
  DASHBOARD_SCHEME=http
  [ -z "$DASHBOARD_TLS_CERT" ] || DASHBOARD_SCHEME=https
  info "Dashboard：${DASHBOARD_SCHEME}://${DASHBOARD_BIND}:${DASHBOARD_PORT}（用户 ${DASHBOARD_USER}）"
fi
if [ "$ENABLE_REPORT" = "1" ]; then
  info "心跳上报：${REPORT_URL}（节点 ${REPORT_NAME}，类型：${NODE_TYPE}）"
fi
if [ "$ENABLE_ADMIN_API" = "1" ]; then
  info "Admin API：已启用（后台可远程下发配置，签名容差 ${ADMIN_SKEW}s）"
fi
warn "请妥善保管 token 与 Dashboard 密码"
