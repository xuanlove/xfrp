# XFrp — 内网穿透集中化管理平台

XFrp 基于 [frp](https://github.com/fatedier/frp) **二次开发**，保留原版全部内网穿透能力，并围绕「运维集中化」和「社区化场景」扩展了完整的管理能力：远程配置下发与回滚、心跳监控、节点一键安装、公共节点目录与社区审核、多角色 RBAC、2FA、异步任务队列、AI 审核、邮件 / Webhook 通知。

- **XFrp 已发布版本**　[v0.71.0](https://github.com/xuanlove/xfrp/releases/tag/v0.71.0)。提供 17 个平台与架构组合的客户端和服务端包，以及预构建的 Web 安装包。升级前请阅读[安装与回退指南](web/deploy/INSTALL.md)。
- **当前源码的 frp 内核**　[v0.72.1](https://github.com/fatedier/frp/releases/tag/v0.72.1)（[e5b06c7](https://github.com/fatedier/frp/commit/e5b06c767f624883bfde83313ff244100d73630b)），要求 Go 1.26.0 或更高版本。已发布的 XFrp v0.71.0 包仍使用旧内核。
- **默认端口**：7000（frp bind）/ 7500（Dashboard）/ 8080（vhost HTTP）/ Web 后端按部署

---

## 目录

1. [核心特性](#一核心特性)
2. [快速开始](#二快速开始)
3. [使用指南](#三使用指南)
4. [运维 / API 参考](#四运维--api-参考)
5. [配置项](#五配置项)
6. [常见问题](#六常见问题)
7. [安全机制](#七安全机制)

---

## 一、核心特性

### frp v0.72.1 内核升级

- 同步上游 v0.70.1 至 v0.72.1 的传输、端口分配、连接释放和配置更新。双端协商成功时 UDP 和 SUDP 可使用二进制编码，旧客户端继续使用兼容格式。
- frpc 默认校验服务端证书。配置了 `trustedCaFile` 时默认只信任指定 CA，设置 `transport.tls.useSystemCa = true` 后同时使用系统 CA。该选项与跳过验证互斥。
- frpc 和 frps 可通过独立的 `metricsServer.port` 提供监控接口。默认关闭，开启时默认监听回环地址。监控认证与管理面板独立，端口和凭据变更需重启。健康检查仅访问 /healthz，读取 /metrics 或启用的 pprof 需配置独立的 metricsServer.user 和 metricsServer.password。
- 源码内核升级不替换历史发行包。安装页默认使用已有 XFrp 正式包。要使用自编译的新版，请先在下载镜像中提供对应的 XFrp 包和校验文件，再向安装脚本传入 `--version 0.72.1`。上游原版二进制不包含 XFrp 管理扩展。


### frps 服务端（Go 扩展）
- 远程配置管理 API（BasicAuth + AdminToken + HMAC-SHA256 + 时间戳四因子）
- 心跳上报（`X-Node-Token` + `X-Node-Id`）
- 配置版本号管理、自动按需重启、`SIGHUP` 热重载（POSIX）/ `POST /api/v2/admin/reload`（Windows）
- **配置文件原子写**（临时文件 → write → fsync → rename），断电 / 崩溃下不读半截配置
- **配置深度合并**：远程下发空值不会覆盖本地安装时写入的 `auth.token` / `webServer.*` / `xfrpReport.*` / `adminAPI.*`
- **掩码值兜底防护**：检测到 `******` 掩码值时跳过敏感字段，防直连攻击者污染 token
- 配置白名单（`bindPort` / `bindAddr` / KCP / QUIC / tcpmux 禁改）
- 敏感字段脱敏（`auth.token` / `adminAPI.nodeToken` / `xfrpReport.nodeToken` / `webServer.password`）
- PID 文件 + 进程保护（stale PID 检测）
- 一键安装脚本生成（`install.sh` 含 `--report-id` / `--admin-token` / `--dashboard`）
- Prometheus `/metrics` 端点（可选）

### frpc 客户端（Go 扩展）
- 一键配置支持临时试连、确认保存和恢复上一次备份（见下文）。
- 仅替换 `common` 段，**保留用户自定义 proxies / visitors**
- token 保护（默认返回 `[PROTECTED]`）

### 管理后端（PHP + ThinkPHP 8 + SQLite/MySQL）
- 节点 CRUD、健康巡检（TCP + API + bindPort 交叉校验）、frps 实时透传
- **远程配置下发 / 校验 / 强制 reload / 版本历史 / 一键回滚**（含掩码还原、allowPorts 规范化）
- 公共节点目录与社区提交、审核、AI 自动审核
- 用户 / 邀请码 / 审计日志 / 系统设置全模块
- JWT + 黑名单撤销、2FA TOTP、图形验证码
- 异步任务队列（健康巡检 / AI 审核 / Token 刷新 / 通知派发）
- Dashboard Token 自动刷新（`token_refresh_hours`）
- 审核结果邮件和 Webhook、节点状态 Webhook、投递记录与可选签名

### 管理前端（Vue 3 + Element Plus）
- 节点管理 / 配置编辑（TOML 双向转换）/ 用户 / 审计 / 邀请码 / 系统设置
- 节点详情一键复制 `curl | bash` 安装命令
- `allowPorts` 字符串编辑（1000-2000,3000）→ 自动转换为 frps 期望的 PortsRange 数组

### 前台公开页
- 公共节点目录（按区域 / 类型筛选）
- 节点编辑可预览访客能看到的连接地址、连接 Token、Dashboard 入口和免密访问范围
- 社区提交需要先登录，验证码、邀请码等选项用于注册流程

---

## 升级与部署兼容性

- 本次更新要求重新登录管理站。改密和修改 2FA 配置会使现有会话失效。
- `frpc` 默认校验 TLS 证书。使用内网 CA 时，在客户端配置 `transport.tls.trustedCaFile`。旧节点迁移期间可显式设置 `transport.tls.insecureSkipVerify = true`。HTTPS 桥接插件也支持独立的 `trustedCaFile`。
- 安装镜像要通过 HTTPS 提供发布包和相应的 `.sha256` 文件，或发布 `frp_sha256_checksums.txt`。也可以用 `--package-sha256` 指定从可信渠道取得的摘要。
- 安装脚本默认将 Dashboard 绑定到回环地址。直接开放 Dashboard 时需配置 `--dashboard-tls-cert` 和 `--dashboard-tls-key`。也可以在回环监听前配置 HTTPS 反向代理。节点安装前会验证传输证书、私钥和节点名。
- 公共节点的巡检和管理目标须为公网地址，自营节点仍可使用内网巡检。通知任务在投递状态不明时显示为 `uncertain`，避免自动重复发送。

## 二、快速开始

### 1. 部署 Web 管理平台

**预构建安装包**　从新版本发布页获取 `xfrp-web-版本.zip` 和同名 `.sha256`。按 [安装与回退指南](web/deploy/INSTALL.md) 检查摘要并解压到新目录，进入 `xfrp-web` 后直接使用安装向导，无需在部署主机运行 npm 或 Composer。打包使用 PHP 8.2 及以上版本。包内 `manifest.json` 记录版本、提交与依赖，`SHA256SUMS` 用于核对文件。开发者可从干净提交执行 `python3 web/deploy/build_web.py --output web-release`，需安装 Git、Python 3.10+、Composer 和 Node.js 22。下列源码安装方式仍可使用。

#### 方式 A：Web 安装向导（推荐）

```bash
cd web
php -S 127.0.0.1:8765 -t public public/router.php
```

浏览器访问 `http://127.0.0.1:8765/install.php`，按向导完成：环境检测 → 数据库 + 管理员账户 → 自动生成密钥 + 建表 → 安装完成。**安装完成后立即删除 `install.php`。**

> 安装锁 `database/.installed.lock` 存在时向导拒绝再次访问；重装需删除锁文件并清空数据库。

#### 方式 B：命令行安装

```bash
cd web
cp .example.env .env                    # 至少修改 DB_DRIVER / JWT_SECRET / ENCRYPT_KEY
composer install

php think xfrp:install                       # 按 .env DB_DRIVER
php think xfrp:install --driver=sqlite        # SQLite
php think xfrp:install --driver=mysql         # MySQL
php think xfrp:install --force                # 强制重建（DROP 表，会丢数据）
php think xfrp:install --upgrade              # 安全升级：仅补字段/表，保留数据
```

| 参数 | 默认 | 说明 |
|---|---|---|
| `--driver / -d` | 读 `.env` | 数据库驱动：`mysql` / `sqlite` |
| `--force / -f` | `false` | 强制重建：先 DROP 所有 `xfrp_*` 表再 CREATE，**会丢失数据** |
| `--upgrade / -u` | `false` | 安全升级：自动 `ALTER TABLE ADD COLUMN` 缺失字段，幂等可重复 |

**生产升级推荐**：`php think xfrp:install --upgrade`，备份 DB 后跑该命令。

#### Nginx 伪静态（核心片段）

```nginx
location ~* (runtime|application|vendor)/ { return 403; }
location ~ /\. { return 404; }

location /admin/ {
    set $is_api 0;
    if ($request_method ~* ^(POST|PUT|DELETE|PATCH|OPTIONS)$) { set $is_api 1; }
    if ($http_authorization != "") { set $is_api 1; }
    if ($http_content_type ~* "application/json") { set $is_api 1; }
    if ($http_accept ~* "application/json") { set $is_api 1; }

    if ($is_api = 1) { rewrite ^(.*)$ /index.php?s=$1&$args last; }
    add_header Vary "Accept, Authorization" always;
    add_header Cache-Control "no-cache" always;
    try_files $uri $uri/ /admin/index.html;
}

location /api/ {
    add_header Cache-Control "no-store, no-cache, must-revalidate" always;
    if (!-e $request_filename) { rewrite ^(.*)$ /index.php?s=$1&$args last; }
}

location / { try_files $uri $uri/ /index.html; }
```

> `location /` 回退到 `index.html`（SPA），不是 `index.php`——否则首页会显示 ThinkPHP 欢迎页。

### 2. 构建前端

```bash
cd web/frontend
npm install

npm run dev              # 管理后台（端口 5173）
npm run dev:public       # 前台公开页（端口 5174）

npm run build:all        # 管理端 + 公开端
npm run build            # 仅管理端 → public/admin/
npm run build:public     # 仅公开端 → public/
```

构建产物位于 `web/public/admin/` 与 `web/public/`。**部署时把 `web/public/` 作为站点根目录**。

### 3. 启动后台异步 Worker（必填）

健康巡检 / AI 审核 / Token 刷新 / 通知派发等异步任务由 `xfrp:queue-work` 常驻消费：

```bash
cd web
php think xfrp:queue-work
# 或后台运行
nohup php think xfrp:queue-work > runtime/queue.log 2>&1 &
```

> 生产环境推荐用 systemd / supervisor 守护（崩溃自动拉起），配置文件见 `web/deploy/`（含 Windows NSSM 说明）。

| 参数 | 默认 | 说明 |
|---|---|---|
| `--once` | — | 处理一条任务后退出（适合 crontab 调度，无需守护） |
| `--max-jobs=N` | `0` | 最多处理 N 条后退出（`0`=不限制） |
| `--queue=NAME` | （全部） | 仅消费指定队列 |
| `--sleep=N` | `3` | 队列空闲时休眠秒数 |
| `--memory=N` | `128` | 内存占用超 N MB 后自动退出 |

普通任务失败自动重试，单任务最多 `attempts=3`，按 `60s × attempts` 线性退避；Worker 崩溃超过 30 分钟的任务可被其他 Worker 重新认领。

### 4. 配置 crontab（必填）

```bash
# 节点健康巡检（必填，否则 Dashboard "节点状态" 不会自动刷新）
*/5 * * * *  cd /path/to/web && php think xfrp:node-monitor            # 自营节点
*/5 * * * *  cd /path/to/web && php think xfrp:public-node-monitor    # 公共节点

# Dashboard Token 自动刷新（必填，若启用了 token_refresh_hours）
*/5 * * * *  cd /path/to/web && php think xfrp:token-refresh

# AI 自动审核（选填，仅 ai_auto_apply=1 时生效）
*/10 * * * * cd /path/to/web && php think xfrp:ai-audit

# 数据保留清理（推荐每日一次；保留期在系统设置中调整）
30 3 * * *   cd /path/to/web && php think xfrp:cleanup

# 数据库备份（推荐每日一次，保留最近 7 份）
0 4 * * *    cd /path/to/web && php think xfrp:backup --keep=7

# 环境自检（可选，输出 PHP 扩展/密钥/DB/Redis/Worker 状态）
# 0 6 * * *  cd /path/to/web && php think xfrp:doctor >> runtime/doctor.log 2>&1
```

`node-monitor`、`public-node-monitor`、`token-refresh` 支持 `--now` 同步执行，配合 `--all` 忽略到期判断。`ai-audit` 直接同步执行，不接受这两个选项。
完整示例见 `web/deploy/crontab.example`。

### 4.1 运维命令速查

| 命令 | 用途 |
|------|------|
| `php think xfrp:doctor` | 环境自检：PHP 扩展 / 密钥 / DB / Redis / 多实例文件状态警告 / 运行目录实际读写 / Worker 心跳 / 调度记录 |
| `php think xfrp:cleanup` | 数据保留清理：统计明细先聚合到日表再删除（保留可用率历史）、清理已结束任务与审计日志；支持 `--dry-run` |
| `php think xfrp:backup` | 数据库备份：SQLite 用 `VACUUM INTO`（在线一致性）、MySQL 用 `mysqldump --single-transaction`；支持 `--keep=N` |
| `php think xfrp:key-rotate` | 轮换 `ENCRYPT_KEY`，先预写兼容密钥，再重加密所有加密字段（含公共节点连接 Token），最后切换主密钥。中断后可重跑，旧密钥保留在 `ENCRYPT_KEY_LEGACY`。支持 `--dry-run`，非交互环境需显式 `--yes`。两类节点的 `dashboard_token` 均按明文存储，由 Dashboard 令牌刷新功能独立管理。轮换存储密钥不会撤销已发出的访问凭据。 |

**数据保留设置**（系统设置，`xfrp:cleanup` 读取，`0`=永久保留）：`cleanup_stats_retention_days`（默认 7）/ `cleanup_jobs_retention_days`（默认 7）/ `cleanup_audit_retention_days`（默认 90）。超过保留期的节点统计明细会按「节点+日」聚合到 `xfrp_node_stats_daily`（记录检测次数/健康次数/延迟累加），可用率查询自动合并日聚合数据，30 天可用率不会因明细清理而失真。

**Queue Worker 守护**：裸跑 `nohup` 无法在崩溃后自动拉起，生产环境请使用 `web/deploy/` 下的 systemd unit（`xfrp-queue-work.service`）或 supervisor 配置（`xfrp-queue-work.conf`），Windows 用 NSSM，详见 `web/deploy/README.md`。

### 5. 一键安装 frps 节点

新建节点保存后，后台自动生成 `curl | bash` 安装命令，节点详情页可一键复制。在节点服务器上以 root 执行：

```bash
curl -fsSL https://xfrp.example.com/install.sh | bash -s -- \
  --download-base https://xfrp.example.com/release/packages \
  --bind-port 7000 \
  --tls-cert /etc/ssl/xfrp/fullchain.pem --tls-key /etc/ssl/xfrp/privkey.pem \
  --tls-server-name node-1.example.com \
  --token "your-frps-token" \
  --dashboard --dashboard-port 7500 --dashboard-user admin --dashboard-pass 'StrongPass!' \
  --report \
  --report-url https://xfrp.example.com \
  --report-name "node-1" \
  --report-token "node-token-shared-with-backend" \
  --report-id 42 \
  --admin-api \
  --admin-token "admin-secret-shared-with-backend" \
  --admin-skew 300
```

证书的 SAN 应覆盖后台登记的节点域名或 IP。一键命令会填入该节点名，并在终端提示证书与私钥路径。无人值守安装需显式传入这两个路径。使用私有 CA 时，安装命令添加 `--tls-ca /path/to/ca.pem`，并通过可信渠道将 CA 公有证书分发给客户端。frpc 可在一键配置页填写本机 CA 文件路径与 TLS 服务器名称，也可在配置文件中设置 `transport.tls.trustedCaFile` 和 `transport.tls.serverName`。

安装脚本验证发布包 SHA-256、传输证书链和候选配置，再替换安装文件并启动服务。后台有独立的 Dashboard 地址 `api_base_url`。安装时启用了 HTTPS 心跳和 systemd，脚本会让后台从自己的网络验证该地址是否可访问并能通过认证。远端 Dashboard 可使用 HTTPS 直连或 HTTPS 反向代理。

升级使用 `--inherit`，沿用配置中的监听、凭据和配置版本。轮换传输证书可在同一命令中传入新的证书和私钥路径。更换 CA 时，先在客户端信任新旧 CA，再轮换服务端证书，确认客户端已迁移后移除旧 CA。全新生成配置使用 `--fresh`。

`--report-token`、`--report-id` 和 `--admin-token` 分别对应后台节点的 `node_token`、`id` 和 `admin_secret`。

卸载：`bash /usr/local/xfrp/install.sh --uninstall`（先上报 offline 再停服务）；加 `--purge` 一并删除安装目录。

### 6. 构建 Go 二进制（17 平台交叉编译）

```bash
cd frp

make all              # fmt + web + build（含内嵌 Web UI）
make frps / frpc      # 单独构建
make web              # 构建 frps/frpc 内嵌 Web UI（需 Node.js）

# 全平台交叉编译（17 平台 × frps + frpc = 34 个二进制）
make -f Makefile.cross-compiles

# 打包发布包（自研工具解决 Windows tar 无法设置 0755 的问题）
go build -o tools/xfrp-pack/xfrp-pack.exe tools/xfrp-pack/main.go
tools/xfrp-pack/xfrp-pack.exe -version 0.72.1 -in release -out release/packages
```

发布包结构：`frp_0.72.1_<platform>/{frps,frpc,frps.toml,frpc.toml,LICENSE}`，二进制 `0755`、配置 `0644`；Linux/Darwin/FreeBSD/OpenBSD/Android → `tar.gz`，Windows → `zip`。

> **必须在 `frp` 目录下运行** `xfrp-pack.exe` —— 它会从当前目录读取 `conf/frps.toml` / `conf/frpc.toml` / `LICENSE`。

### 7. 初始账号

Web 安装向导会要求设置管理员密码。远程安装需在 PHP 运行环境配置 `XFRP_INSTALL_TOKEN`，并通过 HTTPS 提交安装令牌。命令行初始化前设置 `XFRP_INITIAL_ADMIN_PASSWORD`，管理员用户名为 `admin`。密码须为 8–72 字节并包含大小写字母与数字。首次登录后需要修改初始密码。已有站点请轮换历史默认账户密码，并禁用不再使用的示例账户。

## 三、使用指南

### 系统架构与关键链路

```
浏览器 / frpc / frps / install.sh
        │  HTTP / curl|bash
        ▼
Web 入口 (public/index.php) ── install.php / install.sh
        │
        ▼
ThinkPHP 8 多应用（admin + api + common）
        │           │
        │           └─ JWT / AuditLogger / FrpsApiClient / JobService / ...
        │
        ├─────────────────┬──────────────────┐
        ▼                 ▼                  ▼
   MySQL/SQLite      frps 节点          frps 节点
                     (心跳上报)        (配置下发)
                       │                   │
                 XFrpReporter          Admin API
                  /api/nodes/         /api/v2/admin/*
                  heartbeat           (HMAC 签名)
```

- **后台 → frps**：配置下发走 `/api/v2/admin/config` + HMAC 签名，与心跳 `nodeToken` 分离
- **后台 ← frps**：心跳由 frps 主动调用 `/api/nodes/heartbeat`（`X-Node-Token` + `X-Node-Id`）
- **后台 → frpc**：frpc 调用 `/api/nodes/:id/frpc-config` 拉取 common 段
- **后台 → 节点服务器**：通过 `curl ... | bash -s -- ...`，install.sh 自动下载对应架构 frps 并注册心跳
- **后台内部**：Cron 触发的健康巡检 / 社区审核走异步 `JobService` 队列

### 运行状态与任务中心

- 首次登录后查看「运行状态」。Web 与 CLI 的运行目录分别做临时文件创建、写入、读回和删除。CLI 一栏来自最近一次 `php think xfrp:doctor`，使用 `--skip-db` 时不更新记录。
- 默认队列的常驻 Worker 约每 15 秒记录一次心跳，`--once` 不计入常驻心跳。心跳超时可能由长任务引起，结合到期积压时间、处理中数量和超期租约判断。没有心跳记录时显示未知，空队列不能证明进程存活。
- 六条定时命令记录最近启动、结束、成功时间及退出码。预期间隔默认与上方 crontab 示例一致，连续超过两倍间隔未启动时提示过期。可通过环境变量按秒覆盖，例如 `XFRP_CRON_NODE_MONITOR=600`。命令名去掉 `xfrp:` 后转大写并将连字符换成下划线。手动执行同名命令同样产生记录，`--now` 和清理预览除外。命令成功入队与实际任务成功分开显示。
- 在自营节点详情查看「接入检查」。心跳过期阈值默认 180 秒，可在环境变量中设置 `XFRP_HEARTBEAT_STALE`，单位秒，最小 30 秒。最近一次检测记录独立于心跳，点击「立即检测」复核管理链路。平台版本、节点保存版本和运行版本可能不同，未上报时不推断已生效。业务隧道需要通过客户端实际收发验证。
- 在「任务中心」按任务编号、状态、节点 ID、类型或日期查找任务。批量任务在产生逐节点结果后可按节点筛选。只允许对已完成巡检中有明确故障的节点发起复查。每个原任务与节点组合只创建一次复查任务，重复请求返回已有编号。复查只尝试一次，失败后可查看新任务，或从节点详情直接检测。通知投递不确定时不自动重发。
- 新节点在进入公开目录时默认只展示基本信息。自营节点由有节点写权限的角色设置，社区节点由管理员设置，且只有通过审核并可见时才公开。关闭连接地址会撤销连接 Token 公开权限，关闭 Dashboard 入口会撤销免密访问权限。公开面板链接会去掉查询参数与片段，含用户信息的 URL 不展示。预览只说明令牌是否对访客可见，不显示明文。撤销前已发出的凭据应另行轮换。
- 匿名获取 frpc 配置需要节点标签为 official 或 public、已公开且允许展示连接地址。私有节点和隐藏地址的节点仍须通过节点认证。配置下载默认保留 `[PROTECTED]`，获取真实令牌仍需有效的节点令牌与显式请求。

### 节点管理流程

1. **新建节点** → 后台加密存储 `api_password` / `node_token` / `admin_secret`，返回 `install_command`
2. **节点服务器执行一键命令** → 自动下载 frps、生成 `frps.toml`、注册 systemd、心跳注册
3. **后台立即健康检测** → TCP 端口探测 + frps admin API 探测 + bindPort 交叉校验
4. **远程配置下发** → 后台编辑 frps 配置 → HMAC 签名 PUT 到 `/api/v2/admin/config` → frps 原子写 + 自动 reload / restart
5. **异常告警** → 心跳超时 / 连续失败 → 邮件 / Webhook 通知 → 状态自动标记

### 配置下发与回滚

| 操作 | 接口 | 行为 |
|---|---|---|
| 读取当前配置 | `GET /admin/nodes/:id/config` | 含敏感字段掩码（`******`） |
| 下发配置 | `PUT /admin/nodes/:id/config` | 含掩码字段时**自动用旧配置还原**（防 token 污染），无需重启字段 reload，需重启字段自动 graceful restart；`allowPorts` 自动规范化为 frps 期望的 PortsRange 数组 |
| 校验配置 | `POST /admin/nodes/:id/config/validate` | 透传 frps validate，仅返回 valid / errors |
| 强制 reload | `POST /admin/nodes/:id/config/reload` | 从文件重新加载（Windows 必需） |
| 查看历史 | `GET /admin/nodes/:id/config/history` | 版本号 / 操作者 / 时间 / 应用状态（含 v1 初始） |
| 回滚 | `POST /admin/nodes/:id/config/rollback` | 回滚到指定版本，同样执行掩码还原 + allowPorts 规范化 |

### 自营节点分批变更

管理员或超级管理员在「分批变更」打开 `/admin/rollouts`，首版仅支持调整 `allowPorts`。升级前备份数据库和配置，在 `web` 目录运行 `php think xfrp:install --upgrade`，重启同版本的默认队列 Worker（`php think xfrp:queue-work`）。无需改动社区节点或原版 frps。

1. 勾选 1–50 台自营 XFrp 节点或使用已保存的分组。首台为试点，其后每批 1–10 台，默认 2 台。预检时固定顺序、基准版本和目标范围。删除分组不会改变已有计划。
2. 核对每台的端口差异、重启预期、受影响的在线代理和验收方式。需启用独立管理密钥、签名管理接口和身份匹配的节点上报。平台、保存、运行版本或最近 120 秒心跳不一致，在线代理清单不完整、超过 2000 条，或新范围会排除在线 TCP/UDP 端口时阻止执行。离线代理和将来新建的代理需另行核对。
3. 确认试点。每台执行前重新检查，登记版本后只发送端口字段。收到对应运行版本和新心跳后，再通过受控隧道实际收发。每批结束需要管理员确认下一批。批内逐台执行，出现异常即暂停，不自动重启节点。
4. 等待版本或心跳达到 120 秒仍未确认时暂停。恢复 Worker 后有登记版本的步骤只复核，不重复下发。结果未知时先恢复可信连接并复核。复核成功后若本批仍有节点，需明确确认继续。下发前已发生版本冲突时，重新核对清单并新建计划。
5. 只勾选本次已生效的节点回滚。系统按顺序将各自原来的端口范围写成新版本，重新验收。已有更高平台版本的节点会跳过，保留其后续修改。开始回滚后，未执行的正向批次不会自动继续。

默认人工验收。实际通过隧道收发后填写验证方法和结果，不要写入凭据。如需自动验收，在 Web 和 Worker 使用的 `web/config/rollout.php` 中按节点 ID 配置专用 TCP 回显代理，保存配置后重启 Worker。例如节点 12 已在登记地址的 26001 端口运行名为 `ops-echo` 的受控代理，可使用下列配置。

```php
<?php
return ['probes' => [12 => ['name' => 'ops-echo', 'port' => 26001]]];
```

只允许可信来源访问回显服务。服务应在 3 秒内原样返回包含换行符的随机测试行。已配置的代理不在线、名称或端口不符时不能改用人工方式绕过。升级时保留此配置。PR 回归由 `web/tests/rollout_smoke.py` 和 `web/tests/rollout_browser.py` 使用隔离的五对 frps / frpc 执行。

### `allowPorts` 规范化（前端字符串 → frps 数组）

前端以字符串 `1000-2000,3000` 编辑，下发前由后端 `ConfigCompiler::normalizeAllowPorts()` 自动转换：

| 输入 | 输出 |
|---|---|
| 空串 / null / `[]` | 移除字段（frps omitempty） |
| `"1000-2000,3000,4000-5000"` | `[{"start":1000,"end":2000},{"single":3000},{"start":4000,"end":5000}]` |
| `[["1000-2000","3000"]]`（字符串数组） | `[{"start":1000,"end":2000},{"single":3000}]` |
| `[{"start":1000,"end":2000},{"single":3000}]` | 保形 |
| `"abc"` / `"3000-1000"` / `"70000"` / `123` | HTTP 400 + 明确错误信息 |

---

## 四、运维 / API 参考

### Admin API（`/admin`，需 Bearer JWT）

中间件链：`Cors → JsonBody → JwtAuth` + `AdminRateLimit`。

**认证**

| 方法 | 路径 | 功能 | 权限 |
|------|------|------|------|
| POST | `/admin/auth/login` | 登录（验证码 + 2FA 两步），返回 JWT 或预认证 token | 公开 |
| POST | `/admin/auth/login/totp` | 2FA 第二步 | 公开 |
| POST | `/admin/auth/logout` | 登出，撤销 token（黑名单） | 已登录 |
| GET | `/admin/auth/profile` | 当前用户信息（含 `totp_enabled`） | 已登录 |
| PUT | `/admin/auth/password` | 修改密码（撤销旧 token） | 已登录 |
| GET / POST | `/admin/auth/totp/setup` `/confirm` | 2FA 绑定 | 已登录 |
| POST | `/admin/auth/totp/disable` | 解绑 2FA | 已登录 |

**节点管理**

| 方法 | 路径 | 功能 | 权限 |
|------|------|------|------|
| GET | `/admin/nodes` | 节点列表（脱敏） | 已登录 |
| POST | `/admin/nodes` | 创建节点，**返回 `install_command`** + v1 历史 | superadmin/admin/operator |
| GET | `/admin/nodes/:id` | 节点详情（含 `install_command`、`has_admin_secret`） | 已登录 |
| PUT | `/admin/nodes/:id` | 更新节点（可单独传 `admin_secret`） | superadmin/admin/operator |
| DELETE | `/admin/nodes/:id` | 软删除（**覆写敏感字段后删除**） | superadmin/admin/operator |
| POST | `/admin/nodes/:id/check` | 健康检测 | superadmin/admin/operator |
| POST | `/admin/nodes/check-all` | 入队全部节点巡检，返回 `job_id` | superadmin/admin/operator |
| GET | `/admin/operations` | 环境、队列和定时命令状态 | superadmin/admin/operator |
| GET | `/admin/jobs`、`/admin/jobs/:id` | 查询任务与脱敏结果。列表支持 status、type、keyword、node_id、from、to、page、pageSize | superadmin/admin 可查全部，operator 仅自营巡检与复查 |
| POST | `/admin/jobs/:id/recheck` | 正文传入 `node_id`，返回单节点复查任务编号 | superadmin/admin，operator 仅自营巡检 |
| GET | `/admin/nodes/:id/{server-info,clients,proxies,stats,uptime,uptime-summary}` | frps 透传 / 统计 / 可用率 | 已登录 |

**节点配置**

| 方法 | 路径 | 功能 | 权限 |
|------|------|------|------|
| GET / PUT | `/admin/nodes/:id/config` | 读取 / 下发配置 | 已登录 / superadmin+admin |
| POST | `/admin/nodes/:id/config/validate` | 校验配置 | superadmin+admin |
| POST | `/admin/nodes/:id/config/reload` | 强制 reload | superadmin+admin |
| GET / POST | `/admin/nodes/:id/config/history` `/rollback` | 配置版本历史 / 回滚 | 已登录 / superadmin+admin |

**公共节点 / 用户 / 邀请码 / 审计 / 设置**

| 模块 | 关键端点 |
|------|---------|
| 公共节点 | `/admin/public-nodes` 支持 `?mine=1`、`/pending`，按节点 ID 追加 `/revisions`、`/withdraw`、`/approve`、`/reject`、`/ai-audit`、`/check` |
| 通知投递 | GET `/admin/notifications?event_id=...`，POST `/admin/notifications/test` 或 `/admin/notifications/:id/resend`，均需明确确认 `confirm=true` |
| 用户 | `/admin/users` CRUD + 软禁用 |
| 邀请码 | `/admin/invite-codes` `/batch` `/cleanup` |
| 审计 | `/admin/audit-logs` 多维度筛选 |
| 设置 | `/admin/settings` GET/PUT（仅 superadmin） |

### API（`/api`，节点 & 前台对接）

| 方法 | 路径 | 功能 | 鉴权 |
|------|------|------|------|
| GET | `/api/auth/captcha` `/auth/settings` | 验证码 / 公开设置 | 公开 |
| POST | `/api/auth/register` | 用户注册（按注册模式） | 公开 |
| GET | `/api/public/nodes`、`/api/public/nodes/:id`、`/api/public/nodes/featured` | 公开目录、详情、自营精选，按节点设置返回字段 | 公开 |
| POST | `/api/public/nodes/submit` | 社区提交 | 已登录 |
| POST | `/api/nodes/register` `/heartbeat` | frps 启动注册 / 心跳 | Node Token（含 `X-Node-Id`） |
| GET | `/api/nodes/:id/frpc-config` | frpc 拉取 common 段（污染 token 时返回 500） | 控制器内鉴权 |

### frps 管理接口 `/api/v2/admin/*`

需 `adminAPI.enable = true`，使用**独立的 admin Token**（与心跳 token 分离）。

| 方法 | 路径 | 功能 |
|------|------|------|
| GET | `/api/v2/admin/config` | 返回当前配置（敏感字段脱敏）+ 版本号 |
| PUT | `/api/v2/admin/config` | 校验 → 原子持久化 → 应用；敏感字段遇 `******` 掩码值跳过（兜底防护） |
| POST | `/api/v2/admin/config/validate` | 仅校验 |
| POST | `/api/v2/admin/reload` | 从文件重载并应用 |
| POST | `/api/v2/admin/restart` | graceful 重启 frps 进程 |

远程管理接口需要 HTTPS、BasicAuth 和签名。签名输入依次为 `xfrp-admin-v2`、HTTP 方法、请求路径及查询字符串、Unix 秒级时间戳、一次性 nonce 和正文 SHA-256 十六进制摘要，使用换行连接。以 `adminAPI.nodeToken` 计算 HMAC-SHA256，通过 `X-Signature` 发送十六进制结果。同时发送 `X-Admin-Token`、`X-Timestamp` 和 `X-Nonce`。PHP 管理端与 frps 需同时升级以使用新签名格式。

### frps 透传 / frpc 一键配置

**先试连，再保存**　从 frpc 面板拉取后核对服务地址、端口、TLS、CA 路径及变更字段。首次点“一键应用配置”只在当前进程试连。切换节点需明确提供目标凭据，不能复用掩码。登录失败保留原连接。试连成功后用实际代理收发确认业务可用，再点“保存，重启后继续使用”。没有保存时，重启仍读取原文件。

保存仅适用于可读写、可无损编辑的普通本地 TOML。模板、符号链接、动态认证、仅命令行启动、其他格式和无法保真的结构只提供试连。保存前检查文件版本，外部编辑导致冲突时应先核对文件、重新试连。仅修改连接参数，保留本地管理面板、代理、访问者、includes 与 Store。跨节点清除旧客户端证书、私钥、CA 和服务器名，按需重新指定信任信息。备份与配置含凭据，请限制目录权限。

**恢复**　每次保存覆盖同目录唯一的 `.quick.bak` 备份，保留上一版 TOML。点“恢复上次备份”仅恢复磁盘，重启后回到原节点。若客户端无法启动，停服并保留故障现场后，可将该备份复制为原配置，核对权限后重启。备份首行为校验注释。

面板认证接口包括 `POST /api/config/fetch`、`POST /api/config/apply` 和 `GET /api/config/quick`。保存使用 `POST /api/config/save`，请求体中的 `id` 为成功试连后返回的 `state.trial`。恢复使用 `POST /api/config/restore`，传入当前 `restore` 标识。保存与恢复均不接受客户端指定的文件路径或配置正文。


- 透传：`/api/v2/system/info`、`/api/v2/system/prune`、`/api/v2/clients`、`/api/v2/clients/:key`、`/api/v2/proxies`、`/api/v2/proxies/:name`、`/api/v2/proxies/:name/traffic`
- frpc：`POST /api/config/fetch`、`POST /api/config/apply`

### frps 公共端点

| 方法 | 路径 | 功能 | 启用条件 |
|---|---|---|---|
| GET | `/healthz` | 健康检查，返回 `200`（K8s liveness） | 始终挂载 |
| GET | `/metrics` | Prometheus 指标 | `enablePrometheus = true` |
| GET | `/favicon.ico` `/static/*` | Web UI 资源 | 始终挂载 |
| GET | `/` | Dashboard SPA 入口（`?token=` 重定向） | `webServer.port > 0` |
| GET | `/debug/pprof/*` | Go pprof 性能分析 | `webServer.pprofEnable = true`（**生产必关**） |

### 节点鉴权头（`/api/*`）

| 鉴权类型 | 必填头 | 适用 |
|---|---|---|
| 私有节点 | `X-Node-Token` + `X-Node-Id`（也支持 query `?node_id=`） | `xfrp_nodes`（自营节点 / 一键安装的 frps） |
| 公共节点 | `X-Public-Node-Token` + `X-Public-Node-Id`（也支持 query `?public_node_id=`） | `xfrp_public_nodes`（前台公开页节点） |

> 两个 Token 都使用 `hash_equals()` 防时序攻击；都 AES-256-GCM 加密存储；鉴权通过后节点对象注入到 `$request->currentNode`。

### 公共目录质量与修订

访问公共节点目录，按“近期可用”筛选，或请求 `GET /api/public/nodes?status=recent`。该条件在分页前执行。列表和详情中的 `quality` 含最后检查时间、当前巡检间隔以及 `day`（24 小时）和 `week`（7 天）两组滚动统计。自营精选节点仍使用原有的独立监控。

- 巡检从平台发起 TCP 检测。可达率等于可达次数除以有效检查次数。Dashboard 降级但 TCP 成功仍算可达。未执行或目标无法安全解析时不记为 TCP 失败。无样本显示“—”。访客本地网络延迟、协议兼容和业务收发请另行试连。
- 覆盖率按当前间隔将最近 24 小时或 7 天划分为时段，计算有有效样本的时段占比，末尾不足一个间隔按一段计。同一时段的多次有效检查计入可达率，但只覆盖一段。新节点没有历史样本时显示等待巡检，启用监控前的空白不会补成成功或故障。
- “近期可用”要求监控开启、当前在线、没有连续失败，最近两个巡检间隔内有有效样本，且 24 小时至少 3 个有效样本、覆盖率 ≥ 80%、可达率 ≥ 90%。离线和恢复沿用连续失败阈值。公共节点连接只允许公网目标，解析结果在发起请求前再次核对。自营节点仍允许内网部署。
- 已登录用户在公共节点列表选择“只看我的提交”，进入详情查看修订记录、驳回原因和处理时间。修订范围为名称、地区、国家、地址、端口、计费、带宽和描述。待审时保留已发布版本，驳回不会替换旧版。审核通过后若更换地址或端口，将清空旧巡检记录和敏感字段的公开授权，管理员应重新核实后再授权。管理凭据不写入版本差异。
- 提交修订、审批和 AI 审核要传当前 `revision`（详情的 `review_seq`，升级前记录初始值为 0）。冲突返回 409，请刷新核对。管理员能查看版本差异和 AI 建议，自动审核仍受现有策略及技术验证约束。撤回公开会立即隐藏条目、撤销公开字段并取消待审版本。已发布节点被隐藏后，批准后续修订不会自行恢复其公开状态。

### 通知、回执与 Webhook 签名

升级前备份数据库、配置、安装锁，暂停旧 Worker 和调度。在 Web 目录执行 `php think xfrp:install --upgrade`，启动新版 `php think xfrp:queue-work`，再恢复调度。旧通知任务保留原处理方式。新审核事件按邮件、Webhook 分渠道入队，节点状态变化通过 Webhook 通知。未开启的渠道只记为跳过。管理员在“通知投递”按事件编号查看各次回执，超级管理员可以向自己的账户邮箱或已保存的回调地址测试投递。

| 状态 | 如何处理 |
| --- | --- |
| 任务完成 | 队列已处理这条投递，继续查看该渠道的回执。 |
| 对端已接受 | Webhook 收到 HTTP 2xx，或 SMTP 已接受邮件。仍需接收方确认业务处理或最终入箱。 |
| 未接受 | 查看 HTTP / SMTP 拒收状态或检查渠道配置。更换回调地址后，旧事件不会投递到新地址。 |
| 投递不确定 | 网络超时或发送后未写回结果。Worker 重启后不会自动重发。先核对接收端记录，确需补发时由超级管理员确认，沿用事件编号并新增一次投递记录。没有回执且任务异常中止时至少等待 90 秒。 |

Webhook 兼容原有 JSON 字段。每次投递均附 `X-XFrp-Event-ID`，接收端应按该值幂等处理。示例内容如下。

```json
{"event":"node_status_change","node":{"id":1,"name":"node-1","tag":"private","region":"","addr":"example.org:7000"},"old_status":"healthy","new_status":"down","occurred_at":"2026-12-23 12:00:00"}
```

公共节点状态事件名为 `public_node_status_change`，节点信息另含 `frp_type`。审核结果用 `node_audit_result`，包含 `node`、`result`、`remark`、`audited_at`。测试事件名为 `notification_test`。

1. 默认不设置 `XFRP_WEBHOOK_SECRET`，旧端可继续按原 JSON 处理。先在 HTTPS 接收端增加验签能力，约定同一随机密钥。
2. 在 Web 和 Worker 所用的私有 `.env` 中设置 `XFRP_WEBHOOK_SECRET`，重启 Worker。不要把密钥放入 URL 或提交到仓库。
3. 发送端额外提供 `X-XFrp-Timestamp`（Unix 秒）和 `X-XFrp-Signature`。接收端以时间戳、事件编号、原始 HTTP 请求体用英文句点连接，计算 HMAC-SHA256 小写十六进制值，加前缀 `sha256=` 后做恒定时间比较。不要重新序列化 JSON。建议拒绝超出 5 分钟的时间戳并保存已处理事件编号。
4. 测试投递并核对接收端日志。确认所有 Worker 均已切换，再在接收端强制要求签名。定时清理命令按审计保留期清理历史投递，并清理 7 天以前的巡检明细。

### RBAC 权限模型

**四角色**：superadmin（全部权限 + 用户角色管理） / admin（除 superadmin 用户管理外的全部权限） / operator（节点读写 + 健康检测，不可下发配置 / 管用户） / viewer（只读）

| 操作 | super | admin | operator | viewer |
|------|:---:|:---:|:---:|:---:|
| 自营节点管理与检测 | ✓ | ✓ | ✓ | ✗ |
| 公共目录提交、本人修订与撤回 | ✓ | ✓ | ✓ | ✓ |
| 社区审核和投递记录 | ✓ | ✓ | ✗ | ✗ |
| 测试投递与人工补发 | ✓ | ✗ | ✗ | ✗ |
| 配置下发 / 校验 / reload / 回滚 | ✓ | ✓ | ✗ | ✗ |
| 用户管理 | ✓ | ✓ | ✗ | ✗ |
| 修改用户角色 | ✓ | ✗ | ✗ | ✗ |
| 邀请码管理 | ✓ | ✓ | ✗ | ✗ |
| 系统设置 | ✓ | ✗ | ✗ | ✗ |
| 审计日志查看 | ✓ | ✓ | ✗ | ✗ |
| 列表 / 详情 / 统计 | ✓ | ✓ | ✓ | ✓ |
| 2FA 自助绑定 / 解绑 | ✓ | ✓ | ✓ | ✓ |

> 业务错误响应默认 HTTP 200，错误码落在 400-599 时自动映射为同值 HTTP 状态（前端均按 `code` 字段判断）。

---

## 五、配置项

### `web/.env`（管理后端环境变量）

| 变量 | 默认 | 说明 |
|------|------|------|
| `APP_DEBUG` | `false` | 调试模式，生产**必须**为 `false` |
| `DB_DRIVER` | `mysql` | 数据库驱动：`mysql` / `sqlite` |
| `DB_HOST` / `DB_NAME` / `DB_USER` / `DB_PASS` / `DB_PORT` / `DB_CHARSET` | — | MySQL 连接信息 |
| `DB_PREFIX` | `xfrp_` | 表前缀 |
| `SQLITE_PATH` | `database/xfrp.sqlite` | SQLite 文件路径 |
| `JWT_SECRET` | — | JWT 签名密钥（安装时自动生成） |
| `JWT_TTL` / `JWT_REFRESH_TTL` | `7200` / `604800` | JWT 有效期 / 续签有效期（秒） |
| `ENCRYPT_KEY` | — | AES-256-GCM 加密密钥（安装时生成，SHA-256 派生） |
| `NODE_DEFAULT_TOKEN` | — | 节点上报默认 token |
| `TRUSTED_PROXIES` | （空） | 受信代理 IP/CIDR 列表（逗号分隔）。部署在 CDN/LB 后时配置：REMOTE_ADDR 命中受信代理才解析 X-Forwarded-For（自右向左取第一个非代理 IP，防伪造）；空 = 只信 REMOTE_ADDR。影响登录锁定与提交限速的按 IP 计数 |
| `CORS_ALLOW_ORIGINS` | （空 → `*`） | CORS Origin 白名单 |
| `REDIS_HOST` / `REDIS_PORT` / `REDIS_PASSWORD` | `127.0.0.1` / `6379` / （空） | Redis（JWT 黑名单优先存储） |
| `CACHE_DRIVER` | `file` | 缓存驱动：`file` / `redis` |
| `DEFAULT_LANG` | `zh-cn` | 默认语言 |

### 系统设置（`xfrp_settings` 表，运行时 key-value）

| 分组 | Key | 默认 | 说明 |
|---|---|---|---|
| **注册 / 登录** | `register_mode` | `closed` | 注册模式：`closed` / `open` / `invite` |
| | `captcha_login` / `captcha_register` | `0` | 登录 / 注册开启图形验证码 |
| | `totp_login` | `0` | 登录强制 2FA（仅 superadmin 不受影响） |
| | `register_default_role` | `viewer` | 新用户默认角色 |
| **网站信息** | `site_title` / `site_url` / `site_icp` / `site_description` / `site_copyright` / `site_favicon` | （空） | 前台公开页站名 / 域名 / ICP / 描述 / 版权 / favicon |
| **下载** | `download_base_url` | （空） | xfrps 发布包下载基础 URL |
| **AI 审核** | `ai_audit_enabled` / `ai_provider` / `ai_base_url` / `ai_api_key` / `ai_model` | `0` / `openai` / — / — / — | AI 审核开关 / 提供商 / 配置 |
| | `ai_auto_apply` | `0` | 是否自动应用 AI 审核结果 |
| | `ai_auto_approve` / `ai_auto_approve_risk` | `1` / `low` | 自动通过开关 / 风险等级阈值 |
| | `ai_auto_reject` / `ai_auto_reject_risk` | `1` / `high` | 自动拒绝开关 / 风险等级阈值 |
| | `ai_temperature` | `0.1` | AI 输出温度 |
| **邮件通知** | `notify_email_enabled` | `0` | 是否发送邮件通知 |
| | `smtp_host` / `smtp_port` / `smtp_username` / `smtp_password` | （空） / `465` | SMTP 服务器 |
| | `smtp_from_email` / `smtp_from_name` / `smtp_encryption` | （空） / `ssl` | 发件人 / 加密方式 |
| **Webhook 通知** | `notify_webhook_enabled` / `notify_webhook_url` | `0` / （空） | Webhook 通知开关 / 接收 URL |
| **节点监控** | `monitor_enabled` | `0` | 是否启用定时巡检 |
| | `monitor_interval_minutes` | `5` | 巡检间隔（分钟） |
| | `monitor_failure_threshold` | `3` | 连续失败判定离线阈值（防瞬时抖动） |
| | `monitor_notify_enabled` | `1` | 巡检发现状态变更是否触发通知 |
| **双 Token 迁移** | `admin_secret_fallback_deadline` | （空） | `Y-m-d H:i:s`，空 = 永不截止。截止后未设独立 `admin_secret` 的旧节点**不再回退**用 node_token 签名（配置下发/回滚/校验/reload 返回明确 400；一键安装命令不再含 `--admin-api`），强制迁移到双 Token 模型 |

> 公开查询键（无需登录可读）：`register_mode` / `captcha_*` / `totp_login` / `site_*` / `download_base_url`，供登录页 / 注册页 / 前台公开页加载。

### `frps.toml`（XFrp 扩展字段）

```toml
# 心跳上报（X-Node-Token）
xfrpReport.enable = true
xfrpReport.apiBaseURL = "https://xfrp.example.com"
xfrpReport.nodeName = "node-1"
xfrpReport.nodeToken = "shared-secret-matching-backend"
xfrpReport.nodeId = 42
xfrpReport.intervalSeconds = 30

# Admin API（X-Admin-Token，独立于 xfrpReport.nodeToken）
adminAPI.enable = true
adminAPI.nodeToken = "admin-secret-matching-backend"
adminAPI.maxSkewSeconds = 300

# PID 文件（POSIX 用于 kill -HUP 重载）
pidFile = "/run/frps.pid"

# 端口白名单（JSON 数组类型：[{start,end} 或 {single}]）
allowPorts = [{ start = 1000, end = 2000 }, { single = 3000 }]
```

| 字段 | 类型 | 默认 | 说明 |
|------|------|------|------|
| `xfrpReport.enable` | bool | `false` | 启用心跳上报 |
| `xfrpReport.apiBaseURL` | string | `""` | XFrp 后端基址 |
| `xfrpReport.nodeName` | string | `""` | 节点标识 |
| `xfrpReport.nodeToken` | string | `""` | 心跳共享密钥 |
| `xfrpReport.nodeId` | int64 | `0` | 节点 ID（**心跳鉴权必填**） |
| `xfrpReport.intervalSeconds` | int64 | `30` | 心跳间隔（秒） |
| `adminAPI.enable` | bool | `false` | 开启 admin 写 API |
| `adminAPI.nodeToken` | string | `""` | HMAC 共享密钥（**与 `xfrpReport.nodeToken` 分离**） |
| `adminAPI.maxSkewSeconds` | int64 | `300` | 时间戳防重放容差 |
| `pidFile` | string | `""` | PID 文件路径 |
| `enablePrometheus` | bool | `false` | 在 Dashboard 端口挂载 `/metrics` |
| `webServer.pprofEnable` | bool | `false` | 启用 Go pprof 调试（**生产建议关闭**） |
| `allowPorts` | array | （空 = 不限） | frpc 允许绑定的端口白名单 |
| `maxPortsPerClient` | int | `0` | 每个 frpc 客户端最大可绑定的端口数（`0`=不限） |
| `subDomainHost` | string | `""` | HTTP/HTTPS 子域名后缀 |
| `auth.tokenSource.type` + `auth.tokenSource.file.path` | string | — | 从文件加载 token（**与 `auth.token` 互斥**） |
| `auth.additionalScopes` | array | `[]` | 鉴权附加作用域（`HeartBeats` / `NewWorkConns`） |

> 完整原版字段参考 `frp/conf/frps_full_example.toml`。

### `install.sh` 关键参数

| 参数 | 说明 |
|------|------|
| `--download-base <url>` | 发布包下载基址 |
| `--version <ver>` | frps 版本号，默认 `0.71.0` |
| `--install-dir <path>` | 安装目录，默认 `/usr/local/xfrp` |
| `--bind-port <port>` | frps 监听端口 |
| `--token <str>` | frpc 连接认证 token（留空随机） |
| `--tls-cert / --tls-key / --tls-server-name` | 传输证书链、私钥绝对路径与证书 SAN 中的节点名 |
| `--tls-ca <path>` | 使用私有 CA 时的本机 CA 文件，用于安装前校验 |
| `--dashboard` | 启用 Dashboard |
| `--dashboard-port / --dashboard-user / --dashboard-pass` | Dashboard 配置 |
| `--report` | 启用心跳上报 |
| `--report-url` / `--report-name` / `--report-token` / `--report-id` | 后台地址 / 节点名 / 节点 token / 节点 ID |
| `--admin-api` | 启用 Admin API（供后台远程下发配置 / 回滚） |
| `--admin-token <str>` | **Admin API 签名密钥**（独立于 `--report-token`） |
| `--admin-skew <sec>` | Admin API 签名时间容差，默认 300 秒 |
| `--no-systemd` | 不安装 systemd 服务（仅解压 + 生成配置） |
| `--uninstall` / `--purge` | 卸载 / 彻底清除 |
| `--fresh` / `--inherit` | 覆盖安装：全新 / 沿用旧配置 |
| `-y / --yes` | 全部默认值，不交互 |

### 双 Token 安全模型

v0.70.1 引入**双 Token 分离**，避免签名密钥与心跳密钥共用导致单点泄露：

| Token | 用途 | frps 配置 | 后台加密字段 | HTTP 头 |
|-----------|------|----------|------------|---------|
| **nodeToken** | 心跳上报 | `xfrpReport.nodeToken` | `node_token_encrypted` | `X-Node-Token` |
| **Admin Token** | 远程配置下发 / 回滚 | `adminAPI.nodeToken` | `admin_secret_encrypted` | `X-Admin-Token`（HMAC 签名） |

> 向后兼容：旧节点未设置 `admin_secret` 时，后台签名请求回退到 `node_token` 校验（**仅过渡期**，建议新节点都生成独立 admin_secret）。

### 数据库表结构

10 张业务表 + 1 张聚合表，统一前缀 `xfrp_`：

| 表 | 作用 |
|----|------|
| `xfrp_users` | 后台用户、角色、状态、强制改密、AES 加密的 TOTP 密钥、恢复码哈希（`recovery_codes`） |
| `xfrp_nodes` | frps 节点（含 `api_password_encrypted` / `node_token_encrypted` / `admin_secret_encrypted` / `dashboard_token` / `token_refresh_hours` / `token_refreshed_at`） |
| `xfrp_node_stats` | 心跳 / 检测产生的统计快照（超过保留期由 `xfrp:cleanup` 聚合后删除） |
| `xfrp_node_stats_daily` | 统计日聚合（`xfrp:cleanup` 生成，按节点+日记录检测数/健康数/延迟累加，供长周期可用率查询） |
| `xfrp_node_configs` | 配置版本历史（JSON + TOML、操作者、IP、应用状态，含 v1） |
| `xfrp_public_probes` | 公共目录有效 TCP 巡检样本 |
| `xfrp_public_revisions` | 提交快照、AI 建议和审核决定 |
| `xfrp_notification_attempts` | 事件编号、渠道、任务、每次投递结果与补发操作人 |
| `xfrp_public_nodes` | 公共节点目录（手动 / 社区提交 + 审核状态 + `frp_type` 区分官方 frp / XFrp） |
| `xfrp_invite_codes` | 邀请码（unused / used / expired） |
| `xfrp_settings` | 系统设置（key-value，含描述） |
| `xfrp_audit_logs` | 审计日志（category/action/target/detail/IP/UA/status；超过保留期由 `xfrp:cleanup` 清理） |
| `xfrp_ops_signals` | Worker、调度、目录自检、节点检测与版本上报的最新记录 |
| `xfrp_jobs` | 异步任务（健康巡检 / AI 审核 / Token 刷新 / 通知派发；已结束任务由 `xfrp:cleanup` 清理） |

> 建表脚本：`web/database/install.sql`（MySQL）/ `web/database/install.sqlite.sql`（SQLite）。升级执行 `php think xfrp:install --upgrade` 自动补表/补列（幂等）。

---

## 六、常见问题

### 1. frps 安装完成后后台收不到心跳？

- 检查 `xfrpReport.apiBaseURL` 是否公网可访问、`--report-token` 与后台 `node_token` 一致、`--report-id` 与后台节点 ID 一致
- 查看 frps 日志（`journalctl -u xfrps -f` 或 `/usr/local/xfrp/frps.log`）
- 后台审计日志 → 节点操作 / 心跳历史可定位 401 原因

### 2. 后台推送配置后 frps 不生效？

- 确认 frps `adminAPI.enable = true` 且 `adminAPI.nodeToken` 与后台 `admin_secret` 一致
- HMAC 签名需要 `X-Admin-Token` + `X-Signature` + `X-Timestamp` 三头齐全；时间戳超出 `maxSkewSeconds`（默认 300s）会被拒
- 后台配置接口返回 `version`，可与 frps 端 `GET /api/v2/admin/config` 对比；不一致时点「强制 reload」

### 3. 安装向导无法再次访问？

安装锁 `database/.installed.lock` 存在时拒绝再次访问。重装需：删除 `.installed.lock` → 清空数据库 → 重新访问 `install.php`。

### 4. 前端登录后报"服务端响应解析失败"？

多为 Nginx/Apache 把 SPA HTML 缓存复用给了 API 请求。在 `location /admin/` 上加 `Vary: Accept, Authorization` 与 `Cache-Control: no-cache`（Nginx 完整配置见「快速开始」）。

### 5. install.sh 覆盖安装失败或卡死？

v0.70.1 起要求覆盖安装强制手动选择「全新安装」或「沿用旧配置安装」。非交互管道模式加 `--fresh`（全新）或 `--inherit`（沿用旧配置）跳过选择；纯 CI 环境无 tty 时必须显式传 `--fresh` 或 `--inherit`，否则脚本会报错退出并提示。

### 6. 怎样让 frps 在配置被远程覆盖时保留安装参数？

v0.70.1 起，frps `PersistConfig` 采用**深度合并**写入：远程空字符串不会覆盖本地安装时写入的 `auth.token` / `webServer.*` / `xfrpReport.*` / `adminAPI.*`，且合并发生在「临时文件 → fsync → rename」的原子写流程里，进程崩溃 / 断电下 frps 不会读到半截配置。

### 7. 配置下发报 "cannot unmarshal string into ... allowPorts of type []types.PortsRange"？

前端 `allowPorts` 字段以字符串形式编辑（如 `"1000-2000,3000"`），frps 期望 JSON 数组。后端 `ConfigCompiler::normalizeAllowPorts()` 会自动转换（见上文 `allowPorts` 规范化章节）。若仍报错请确认后台为最新构建。

### 怎么确认节点配置已生效？

在自营节点的「配置」页签、公共 XFrp 节点详情，或节点配置编辑页查看「配置下发状态」。平台保存版本会早于需要重启的版本的生效确认。状态卡同时显示最近一次下发、最近确认生效的版本、最后心跳与最后检测时间。待确认时每 5 秒刷新，最多持续 2 分钟，也可手动刷新。

「立即检测」展示 TCP 连通性、Dashboard 接口和 frp 端口核对结果。Dashboard 认证失败时可在节点编辑页核对保存的管理凭据。初始配置快照会单独标记，避免将尚未下发的默认值当作节点已生效的版本。

### 8. 怎么批量创建邀请码 / 批量巡检节点？

- 邀请码：`POST /admin/invite-codes/batch`（仅 superadmin+admin）
- 节点巡检：`POST /admin/nodes/check-all` 返回 `job_id`，用 `GET /admin/jobs/:id` 查询进度；也可配置 crontab 调用 `php think xfrp:node-monitor`

### 9. 软删除的节点凭证是否还能恢复？

**不能**。删除（`DELETE /admin/nodes/:id`）前会先用随机值覆写 `api_password_encrypted` / `node_token_encrypted` / `admin_secret_encrypted`，确保凭证不可恢复。审计日志保留删除记录用于追溯。

### 10. 默认账号密码忘了 / 启用了 2FA 但手机丢了？

- 数据库（`xfrp_users` 表）将 `password` 字段改为 bcrypt(新密码) → 用新密码登录后改密
- `totp_secret` 字段清空 → 登录后重新绑定 2FA
- 操作完成后审计日志会保留修改记录

### 11. crontab 完整任务清单？

```bash
# === 以下四行必须加入 crontab ===
*/5 * * * *  cd /path/to/web && php think xfrp:node-monitor            # 节点巡检（自营节点）
*/5 * * * *  cd /path/to/web && php think xfrp:public-node-monitor    # 公共节点巡检
*/5 * * * *  cd /path/to/web && php think xfrp:token-refresh           # Dashboard Token 自动刷新
*/10 * * * * cd /path/to/web && php think xfrp:ai-audit                # AI 自动审核（仅 ai_auto_apply=1 时生效）

# === Queue Worker 常驻进程（不算定时任务） ===
nohup php think xfrp:queue-work > runtime/queue.log 2>&1 &    # 必须长期运行
```

- `monitor_enabled=0` 时，`xfrp:node-monitor` / `xfrp:public-node-monitor` 立即退出（无副作用），但 Dashboard 节点状态不会自动更新，建议保持开启
- `token_refresh_hours=0` 的节点会被 `xfrp:token-refresh` 跳过，不消耗资源
- `--now` 和 `--now --all` 适用于两个巡检命令和 Token 刷新。AI 审核使用 `php think xfrp:ai-audit`。
- 无 Queue Worker 时可手动 `php think xfrp:queue-work --once`（处理 1 条后退出）或 `--max-jobs=10` 配合 cron

### 12. 升级 XFrp 时怎么保留数据？

**从 v0.70.1 升级的注意事项**

1. 先用新版本执行 `php think xfrp:install --upgrade --preview-public`。该命令只读现有数据库，列出会保留原公开范围的节点，以及将停止匿名拉取配置的隐藏 official 节点。所有者和提交者账号仅供联系，历史匿名访问无法追溯到具体用户。请核对现有客户端，必要时改用节点认证或显式允许公开连接地址。
2. 在维护窗口备份数据库、原配置与旧代码，暂停旧 Worker 和计划任务。执行 `php think xfrp:install --upgrade`。首次迁移保留已公开的自营节点、已通过审核且可见的社区节点的字段权限。新建、已删除或此前未公开的节点默认关闭敏感字段公开。
3. 同时更新 Web 和 Worker，恢复计划任务。逐台复核公开范围，用访客窗口核实列表、详情与配置获取结果。再次升级会保留调整后的权限。

```bash
# 1. 备份数据库
mysqldump -u root -p xfrp > xfrp_backup_$(date +%Y%m%d).sql

# 2. 拉取新代码 + 装依赖 + 构建前端
git pull
cd web
composer install
(cd frontend && npm ci && npm run build:all)

# 3. 在 web 目录执行数据库增量迁移
php think xfrp:install --upgrade

# 4. 重启 Queue Worker（让新代码生效）
systemctl restart xfrp-queue-work    # 或你使用的 supervisor / nohup 方式
```

`--upgrade` 会自动检查并 `ALTER TABLE ADD COLUMN` 缺失字段（如 `dashboard_token` / `token_refresh_hours` / `token_refreshed_at` / `frp_type`），幂等可重复执行。**生产环境切勿使用 `--force`（会 DROP 所有表）。**

### 13. 异步任务一直 "processing" 不完成？

如任务处理超过 30 分钟且租约未刷新，先在「运行状态」核对进程与任务，再检查后台日志。

```sql
-- 查堆积的 processing 任务
SELECT id, type, status, reserved_at, attempts FROM xfrp_jobs WHERE status='processing' ORDER BY reserved_at DESC;

-- 重启 Queue Worker 后系统会自动认领 processing 超时（>30 分钟）的任务
```

> 这是 `JobService::RESERVE_TIMEOUT = 1800s` 的崩溃保护机制。

### 14. frps 启动报 "pid file ... already exists and process N appears to be running"？

PID 文件保护机制触发，上一个 frps 异常退出后 PID 文件残留：

```bash
# 1. 确认 N 号进程是否真存在
ps -p <N>

# 2. 若不存在（已崩溃），删除 stale PID 文件后重启
sudo rm -f /run/frps.pid
sudo systemctl restart xfrps

# 3. 若存在（重复启动），先停旧进程再启新进程
sudo kill -TERM <N> && sudo systemctl restart xfrps
```

> 不要在 frps 正常运行期间强行删除 PID 文件——会破坏 supervisor / systemd 的进程监控。

### 15. frps 配置改了不生效？

- **POSIX**：发 `SIGHUP`：`kill -HUP $(cat /run/frps.pid)` 或 `systemctl reload xfrps`（需 systemd unit 配置 `ExecReload=/bin/kill -HUP $MAINPID`）
- **Windows**：SIGHUP 不可用，**必须**用后台「强制 reload」按钮（`POST /api/v2/admin/reload` 带 HMAC 签名），或 `net stop xfrps && net start xfrps`
- reload 失败日志：`reload config failed: ...`，常见原因是 TOML 语法错或字段白名单被违反

### 16. 改了 frps.toml 的 bindPort 怎么不生效？

**bindPort / bindAddr / kcpBindPort / udpBindPort 属于「重启生效」字段**（加载时确定，无法热更），需要 graceful restart frps 而不是 reload。reload 响应中的 `warnings` 数组会列出这些字段。

### 17. xfrp-pack 打包报 "GetFileAttributesEx conf\frps.toml: The system cannot find the path specified"？

必须在 `frp/` 根目录下运行 `xfrp-pack.exe`，它会从当前目录读取 `conf/frps.toml` / `conf/frpc.toml` / `LICENSE`。

---

## 七、安全机制

### 后台限速 / 反暴力

| 场景 | 限速规则 | 存储位置 |
|---|---|---|
| 后台登录（账号密码） | **5 次失败 → 锁 15 分钟**（IP + 用户名） | `runtime/login_fail_<md5>.json` |
| TOTP 二次验证 | **5 次失败 → 锁 15 分钟**（用户 ID） | `runtime/totp_fail_<md5>.json` |
| 后台写接口（POST/PUT/DELETE） | **60 次/分钟/用户/方法**（滑动窗口，命中 `429`） | `runtime/ratelimit/` |
| 公开节点提交 | **5 次/小时/IP**；同 IP **待审核 ≤ 3 条**（防 AI 成本滥用） | `runtime/ratelimit/` + `xfrp_public_nodes` |
| 验证码 | 一次性消费（提交后失效） | `runtime/captcha/` |

### frps 配置校验警告

| 触发条件 | 警告 | 修复 |
|---|---|---|
| `adminAPI.enable = true` 且 `webServer.addr` 非 loopback 且未配 `webServer.tls` | `adminAPI is enabled but webServer.tls is not configured; admin credentials and signatures travel over plain HTTP` | 启用 Dashboard TLS：`webServer.tls.certFile` + `webServer.tls.keyFile` |

### 其他安全机制

| 机制 | 实现 |
|------|------|
| **双 Token 分离** | 心跳 `nodeToken` 与 Admin API `adminSecret` 独立生成、独立存储，避免签名密钥泄露导致心跳被劫持 |
| **JWT 认证** | HS256，jti 唯一；登出 / 改密撤销（Redis 优先，文件回退，**flock 文件锁防并发竞争**）。**浏览器端登录态存 httpOnly Cookie**（`xfrp_token`，SameSite=Lax，HTTPS 自动 Secure，防 XSS 窃取 token）；API 客户端仍可用 `Authorization: Bearer` 头 |
| **CSRF 防护** | Cookie 认证的写请求（POST/PUT/DELETE/PATCH）要求携带 `X-Requested-With` 头（跨站表单/简单请求无法携带自定义头），配合 SameSite=Lax 双保险 |
| **HMAC 防重放** | Admin API 支持 `X-Nonce` 一次性随机值（纳入签名）：同一 nonce 在容差窗口内只能消费一次，阻止时间戳窗口内重放；后台已默认携带 |
| **可信代理解析** | `TRUSTED_PROXIES`（env）：REMOTE_ADDR 命中受信代理才解析 X-Forwarded-For，且**自右向左**取第一个非代理 IP（框架默认取最左值可被客户端伪造）；未配置时只信 REMOTE_ADDR。登录锁定 / 提交限速均依赖此解析 |
| **AI 审核注入防护** | 社区提交字段清洗（去控制/零宽字符、折叠空白、截断）后以明确分隔符包裹进提示词；system prompt 声明提交内容为不可信数据；**技术验证硬门槛**（TCP/API 检测不通过禁止自动通过）不依赖 LLM 结论 |
| **AdminRateLimit** | 后台写接口按用户 + 方法维度滑动窗口限速 |
| **登录限速** | IP + 用户名维度，5 次失败锁 15 分钟 |
| **密码强度** | 改密 ≥ 8 位 + 大小写 + 数字；创建用户 ≥ 6 位；bcrypt 哈希 |
| **强制改密** | 初始 admin `must_change_password = 1`，登录强制跳转 |
| **AES-256-GCM** | 密钥经 SHA-256 派生；加密字段：`api_password` / `node_token` / `admin_secret` / `public_nodes.token` / `users.totp_secret`；支持密钥轮换（`xfrp:key-rotate`，旧密钥降级为 `ENCRYPT_KEY_LEGACY` 回退解密） |
| **2FA TOTP** | RFC 6238，30 秒周期，6 位数字，兼容主流 Authenticator |
| **2FA 恢复码** | 绑定时生成 10 个一次性恢复码（XXXX-XXXX，SHA-256 哈希存储，明文仅显示一次）；验证器丢失可用恢复码登录，命中即消费并记录审计 |
| **图形验证码** | GD 库生成，一次性消费，登录 / 注册可分别开关 |
| **注册模式** | `closed` / `open` / `invite`，邀请码可批量生成 + 有效期 |
| **HMAC-SHA256 签名** | admin 写 API 四因子（BasicAuth + AdminToken + 时间戳 + SHA256），防重放 |
| **字段白名单** | 公开提交 API 用 `Request::only([...])` 严格白名单，禁 `param()` 全量读取，字段长度 / 格式 / 端口范围校验 |
| **配置白名单** | `bindAddr` / `bindPort` / `kcpBindPort` 等字段禁止修改 |
| **配置深度合并** | 远程下发空值不会覆盖本地 `auth.token` / `webServer.*` / `xfrpReport.*` / `adminAPI.*`；遇 `******` 掩码值跳过（防直连污染） |
| **掩码还原（三层防护）** | ① web 端下发/回滚前将 `******` 还原为旧配置真实值；② frps 端深度合并跳过掩码值（防直连攻击者）；③ frpc 拉取检测污染即报 500 |
| **allowPorts 规范化** | 前端字符串 → frps PortsRange 数组自动转换，非法格式 HTTP 400 |
| **脱敏** | 节点详情不返回密文，仅返回 `has_api_password` / `has_node_token` / `has_admin_secret`；GET 配置 `auth.token` 替换为 `******`；frpc 配置默认返回 `[PROTECTED]` |
| **AI 审核 JSON 解析** | 使用括号配平的状态机提取 JSON，避免贪婪正则导致 ReDoS / 误匹配 |
| **原子写配置** | `AtomicWriteFile`：临时文件 → write → fsync → rename，进程崩溃 / 断电下 frps 不会读到半截 JSON/TOML（frps 与 frpc 共享） |
| **软删除凭证回收** | 节点 / 公共节点软删除前先用随机值覆写加密字段，确保凭证不可恢复 |
| **时序攻击防护** | token / HMAC 比对使用 `hash_equals()` / `hmac.Equal()` |
| **CORS** | 白名单 Origin，未配置默认 `*` |
| **审计日志** | 全链路记录（登录 / 配置下发 / 节点操作 / 审核等） |
| **异常处理脱敏** | 不泄露 SQL / 文件路径 / 堆栈 |

---

## 附：本地端到端验证

在 Linux 工作区安装 PHP Composer 依赖并构建同一次检出的 Go 二进制，然后运行端到端测试。测试使用临时 SQLite、临时证书和回环地址。

```bash
(cd web && composer install)
npm --prefix frp/web ci
npm --prefix frp/web run build --workspaces --if-present
make -C frp build
python3 web/tests/xfrp_smoke.py
```

覆盖 Web 安装失败重试、后台登录、Dashboard 连通性、过期配置检测、下发、重启确认、历史回滚、启动失败自动恢复和 frpc 证书校验后的 TCP 转发。节点 Admin API 以 `version` 返回已持久化版本，以 `applied_version` 返回最后完全生效的版本。相同版本的相同配置提交可以安全重试，冲突的提交返回 HTTP 409。本机编辑已编号的配置后，需要递增 `xfrpConfigVersion` 再重载。
后台配置编辑提交读取时的 `base_version` 和实际修改字段。其他 API 调用方可在 PUT 正文中传入 `base_version` 来拒绝过期更新。需要重启的远程配置会在节点磁盘保留上一份可用配置。新版本启动失败后，节点恢复旧配置，平台继续按历史记录递增尝试版本，并使用上一可用快照进行配置拉取和后续增量下发。管理端会显示失败记录和当前可下发版本。发生编辑冲突时可比较字段并保留未提交修改。

包含 Go 模板的配置由节点本机维护。远程写入和预校验会提示模板冲突，节点心跳和 Dashboard 查询可以继续使用。

### 验证矩阵与发布

| 范围 | 入口 |
| --- | --- |
| Go 包级测试 | `make -C frp test`，以及 CI 的 Linux 和 Windows 包级测试。Linux 另跑客户端和服务端竞态检查。 |
| 上游 frp 数据面和协议 | `make -C frp e2e` 验证代理协议和插件。`make -C frp e2e-compatibility-floor` 以 v0.61.0 为基线验证新旧两端；协议代际的支持由基线版本决定。 |
| XFrp 控制面 | `python3 web/tests/xfrp_smoke.py` 使用从同一份源码构建的客户端和服务端，验证 SQLite、重启、自动恢复和 TLS 隧道。Windows CI 还运行代理及 Dashboard API 的重点用例。 |
| MySQL 生命周期 | CI 运行 `python3 web/tests/mysql_smoke.py`，在本地 MySQL 服务创建临时数据库，验证安装中断重试、重复升级、任务认领、配置竞争和备份恢复。 |

上游 frp 的数据面和协议兼容性与 XFrp 的远程配置、心跳、Web 安装器和数据库迁移分别验收。根目录 `XFrp CI and release draft` 工作流记录通过集成测试的提交、工具链和构建产物摘要。选中版本标签并手动开启 `draft_release` 时，测试通过后会为当前仓库生成包、SHA-256 清单和 GitHub Release 草稿。部署前保留旧版本安装包、节点配置和数据库备份，先在试点节点验证心跳、重启回退和代理连通性。

---

## 附：单元测试

Go 侧（frp 目录）：

```bash
make test                          # 全量（含上游测试）
go test ./server/... ./pkg/util/...   # XFrp 扩展针对性测试
```

覆盖：`deepMergeMap` 掩码/空值保护矩阵（含 dst 缺失 section 的防护）、`AtomicWriteFile` 原子性/并发覆盖/失败清理、`SignAuthMiddleware` 签名/时间戳/nonce 防重放、心跳抖动与退避边界（`nextReportInterval`）。

PHP 侧（web 目录，PHPUnit）：

```bash
cd web
php vendor/bin/phpunit
```

覆盖：`ConfigCompiler`（allowPorts 规范化矩阵 / 白名单 / 需重启字段 diff / TOML↔JSON 往返）、`Encryptor`（round trip / 篡改检测 / legacy 密钥回退 / 轮换流程）、`TotpService`（RFC 6238 官方向量 / 恢复码生成-哈希-消费）、`JobService`（重试退避 / 达到上限标记 failed）。

> 依赖说明：PHPUnit 位于 `require-dev`（`composer install` 后可用）；确保已启用 `mbstring` 和 `pdo_sqlite` 扩展。测试使用临时数据库。
