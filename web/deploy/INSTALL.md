# XFrp Web 预构建包

## 环境

使用 PHP 8.2 或更高版本，Web 和 CLI 均启用 PDO、pdo_sqlite 或 pdo_mysql、curl、openssl、mbstring、json、fileinfo、session 和 zlib。图形验证码与图标功能需 GD。MySQL 备份与恢复需 mysqldump 和 mysql。部署主机无需安装 Node.js 或 Composer。

## 首次安装

1. 从同一次构建取出 ZIP 和对应的 .sha256。在归档目录运行 `sha256sum -c xfrp-web-版本.zip.sha256`，Windows 可用 `Get-FileHash -Algorithm SHA256` 比对。解压进新目录，再进入 xfrp-web，运行 `sha256sum -c SHA256SUMS`。版本、源码提交与 PHP 依赖记录在 manifest.json。
2. 只将 public 设为站点根目录。为 PHP 账号准备可写的 runtime 和 database，安装期间允许在项目根目录创建 .env。生产环境部署 HTTPS，按项目 README 设置 URL 重写。不要对外暴露 .env、备份、vendor 或数据库目录。
3. 从回环地址访问 /install.php。远程安装先设置 XFRP_INSTALL_TOKEN，并通过 HTTPS 输入安装令牌。按向导选择 SQLite 或已创建的 MySQL 数据库。安装完成后移除 public/install.php，收紧 .env 及数据库权限，保留 database/.installed.lock。
4. 首次登录修改管理员密码。以服务账号运行 `php think xfrp:doctor` 和 `php think xfrp:queue-work`，按 deploy 下的服务与计划任务示例配置守护。新建自营测试节点并执行巡检，在任务中心核对结果。

## 升级与回退

1. 进入维护窗口，停止旧 Worker、计划任务和写入。保留整个旧站点。运行 `php think xfrp:backup` 并将备份复制到站点之外，另存 .env（含所有新旧密钥）、安装锁、上传文件、用户自定义配置和证书。先验证备份可恢复。
2. 在独立新目录解压并验证校验清单。移除安装向导，复制原 .env、安装锁与用户文件。使用分批变更时，将原 config/rollout.php 中的受控回显代理配置合并到新文件，确保 Web 和 Worker 使用相同配置。SQLite 使用一致性备份建立新库，保留原库。MySQL 先恢复到独立库验证升级，按实际库名核对 .env。禁止覆盖旧目录或使用 --force。
3. 新目录执行 `php think xfrp:install --upgrade --preview-public`，确认旧节点公开范围与匿名客户端影响后执行 `php think xfrp:install --upgrade`。检查登录、任务、权限和实际隧道，再将 Web 根切到新 public，启动同版 Worker 并恢复调度。
4. 如需回退，先暂停写入与新版 Worker，保存失败现场。切回原代码和原 .env，恢复升级前配套数据库与用户文件，再启动旧版服务。复查任务和隧道后退出维护模式。恢复旧快照会丢失快照后的写入，切换后已有新数据时先核对并迁移差异。
