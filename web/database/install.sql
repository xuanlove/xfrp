-- ============================================================
-- XFrp 管理后台数据库初始化脚本
-- ThinkPHP 8.1 + MySQL 8.0+
-- 表前缀: xfrp_
-- ============================================================

-- 创建数据库
CREATE DATABASE IF NOT EXISTS `xfrp` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `xfrp`;

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ------------------------------------------------------------
-- 1. 管理后台用户表
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `xfrp_users`;
CREATE TABLE IF NOT EXISTS `xfrp_users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(64) NOT NULL COMMENT '用户名',
  `password` VARCHAR(255) NOT NULL COMMENT '密码哈希(bcrypt)',
  `email` VARCHAR(128) DEFAULT '' COMMENT '邮箱',
  `nickname` VARCHAR(64) DEFAULT '' COMMENT '昵称',
  `avatar` VARCHAR(255) DEFAULT '' COMMENT '头像URL',
  `role` VARCHAR(32) NOT NULL DEFAULT 'viewer' COMMENT '角色: superadmin/admin/operator/viewer',
  `status` TINYINT NOT NULL DEFAULT 1 COMMENT '状态: 0=禁用 1=启用',
  `must_change_password` TINYINT NOT NULL DEFAULT 0 COMMENT '是否需要强制修改密码',
  `totp_secret` VARCHAR(255) DEFAULT '' COMMENT 'TOTP密钥(AES-256-GCM加密存储)',
  `totp_enabled` TINYINT NOT NULL DEFAULT 0 COMMENT '是否已启用2FA: 0=否 1=是',
  `recovery_codes` TEXT DEFAULT NULL COMMENT '2FA恢复码(JSON数组,SHA-256哈希存储)',
  `last_login_at` DATETIME DEFAULT NULL COMMENT '最后登录时间',
  `last_login_ip` VARCHAR(45) DEFAULT '' COMMENT '最后登录IP',
  `create_time` DATETIME DEFAULT NULL,
  `update_time` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='管理后台用户';

-- ------------------------------------------------------------
-- 2. frps 节点表（自建/官方/公共节点统一管理）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `xfrp_nodes`;
CREATE TABLE IF NOT EXISTS `xfrp_nodes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(128) NOT NULL COMMENT '节点名称',
  `tag` VARCHAR(32) NOT NULL DEFAULT 'private' COMMENT '标签: official/public/private',
  `region` VARCHAR(64) DEFAULT '' COMMENT '区域，如 中国·上海',
  `country` VARCHAR(32) DEFAULT '' COMMENT '国家',
  -- frps 连接信息
  `server_addr` VARCHAR(128) NOT NULL COMMENT 'frps 监听地址',
  `server_port` INT NOT NULL DEFAULT 7000 COMMENT 'frps 监听端口',
  -- Dashboard API 信息
  `api_base_url` VARCHAR(255) NOT NULL COMMENT 'Dashboard API 基址 http(s)://host:port',
  `api_user` VARCHAR(64) DEFAULT '' COMMENT 'Dashboard BasicAuth 用户名',
  `api_password_encrypted` VARCHAR(512) NOT NULL COMMENT 'Dashboard BasicAuth 密码(AES-256-GCM加密)',
  -- 管理接口鉴权
  `node_token_encrypted` VARCHAR(512) NOT NULL COMMENT '节点令牌(心跳上报鉴权, AES-256-GCM加密)',
  `admin_secret_encrypted` VARCHAR(512) NOT NULL DEFAULT '' COMMENT 'Admin API 签名密钥(独立于node_token, AES-256-GCM加密)',
  -- 配置
  `config_path` VARCHAR(255) DEFAULT '/etc/frps/frps.toml' COMMENT 'frps 配置文件路径(参考用, HTTP下发无需)',
  `full_config_json` LONGTEXT COMMENT '完整 ServerConfig JSON',
  `config_version` BIGINT NOT NULL DEFAULT 1 COMMENT '配置版本号(CAS乐观锁)',
  -- 状态
  `status` VARCHAR(32) NOT NULL DEFAULT 'unknown' COMMENT '综合状态: healthy/degraded/down/unknown',
  `frps_version` VARCHAR(64) DEFAULT '' COMMENT '上报的 frps 版本',
  `last_heartbeat_at` DATETIME DEFAULT NULL COMMENT '最后心跳时间',
  `last_check_at` DATETIME DEFAULT NULL COMMENT '最后检测时间',
  `check_failures` INT NOT NULL DEFAULT 0 COMMENT '连续检测失败次数(防状态抖动)',
  -- 提交者/拥有者
  `owner_id` BIGINT UNSIGNED DEFAULT NULL COMMENT '拥有者用户ID(NULL=系统)',
  `submitter_name` VARCHAR(64) DEFAULT '' COMMENT '公共节点提交者名称',
  `submitter_contact` VARCHAR(255) DEFAULT '' COMMENT '公共节点提交者联系方式',
  -- 备注
  `description` TEXT COMMENT '节点描述',
  `remark` TEXT COMMENT '内部备注(仅管理员可见)',
  -- 公共节点展示字段
  `is_free` TINYINT NOT NULL DEFAULT 1 COMMENT '是否免费: 0=付费 1=免费',
  `bandwidth_limit` VARCHAR(64) DEFAULT '' COMMENT '带宽限制说明',
  `dashboard_url` VARCHAR(255) DEFAULT '' COMMENT '公开 Dashboard URL(可选展示)',
  `dashboard_token` VARCHAR(255) DEFAULT '' COMMENT 'Dashboard 免密访问 token(?token= 参数)',
  `token_refresh_hours` INT NOT NULL DEFAULT 0 COMMENT 'Dashboard Token 自动刷新间隔(小时,0=禁用)',
  `token_refreshed_at` DATETIME DEFAULT NULL COMMENT '上次 Token 自动刷新时间',
  `is_public` TINYINT NOT NULL DEFAULT 0 COMMENT '是否在公开页面展示: 0=否 1=是',
  public_fields INTEGER NOT NULL DEFAULT 0,
  -- 时间
  `create_time` DATETIME DEFAULT NULL,
  `update_time` DATETIME DEFAULT NULL,
  `delete_time` DATETIME DEFAULT NULL COMMENT '软删除',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_name` (`name`),
  KEY `idx_tag` (`tag`),
  KEY `idx_status` (`status`),
  KEY `idx_region` (`region`),
  KEY `idx_owner` (`owner_id`),
  KEY `idx_heartbeat` (`last_heartbeat_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='frps 节点';

-- ------------------------------------------------------------
-- 3. 节点统计快照表（frps 心跳上报归档）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `xfrp_node_stats`;
CREATE TABLE IF NOT EXISTS `xfrp_node_stats` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `node_id` BIGINT UNSIGNED NOT NULL COMMENT '节点ID',
  `snapshot_at` DATETIME NOT NULL COMMENT '快照时间',
  -- 基础信息
  `frps_version` VARCHAR(64) DEFAULT '' COMMENT 'frps 版本',
  `bind_port` INT DEFAULT 0,
  `vhost_http_port` INT DEFAULT 0,
  `vhost_https_port` INT DEFAULT 0,
  `kcp_bind_port` INT DEFAULT 0,
  `quic_bind_port` INT DEFAULT 0,
  `tcpmux_http_connect_port` INT DEFAULT 0,
  `subdomain_host` VARCHAR(128) DEFAULT '',
  `max_pool_count` BIGINT DEFAULT 0,
  `max_ports_per_client` BIGINT DEFAULT 0,
  `heartbeat_timeout` BIGINT DEFAULT 0,
  `allow_ports` VARCHAR(512) DEFAULT '',
  `tls_force` TINYINT DEFAULT 0,
  -- 流量与连接
  `total_traffic_in` BIGINT UNSIGNED DEFAULT 0 COMMENT '累计入站流量(字节)',
  `total_traffic_out` BIGINT UNSIGNED DEFAULT 0 COMMENT '累计出站流量(字节)',
  `cur_conns` BIGINT UNSIGNED DEFAULT 0 COMMENT '当前连接数',
  `client_counts` BIGINT UNSIGNED DEFAULT 0 COMMENT '客户端数',
  -- 代理统计
  `proxy_type_counts` TEXT COMMENT 'JSON: 按类型统计代理数',
  -- 探测元数据
  `tcp_latency_ms` INT DEFAULT 0 COMMENT 'TCP探测延迟(ms)',
  `api_response_ms` INT DEFAULT 0 COMMENT 'API响应时间(ms)',
  `status` VARCHAR(32) DEFAULT 'unknown' COMMENT '本次快照状态',
  -- 完整原始数据
  `raw_server_info` TEXT COMMENT '原始 /api/v2/system/info 响应',
  `create_time` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_node_time` (`node_id`, `snapshot_at`),
  KEY `idx_snapshot` (`snapshot_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='节点统计快照';

-- ------------------------------------------------------------
-- 3b. 节点统计日聚合表（xfrp:cleanup 将过期明细聚合到本表，保留可用率历史）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `xfrp_node_stats_daily`;
CREATE TABLE IF NOT EXISTS `xfrp_node_stats_daily` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `node_id` BIGINT UNSIGNED NOT NULL COMMENT '节点ID',
  `stat_date` DATE NOT NULL COMMENT '统计日期',
  `total_checks` INT NOT NULL DEFAULT 0 COMMENT '总检测次数(不含unknown)',
  `up_checks` INT NOT NULL DEFAULT 0 COMMENT '健康次数(healthy+degraded)',
  `down_checks` INT NOT NULL DEFAULT 0 COMMENT '离线次数',
  `sum_tcp_latency` BIGINT NOT NULL DEFAULT 0 COMMENT 'TCP延迟累加(ms), avg=sum/total',
  `sum_api_latency` BIGINT NOT NULL DEFAULT 0 COMMENT 'API响应累加(ms)',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_node_date` (`node_id`, `stat_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='节点统计日聚合';

-- ------------------------------------------------------------
-- 4. 节点配置版本历史（配置下发审计）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `xfrp_node_configs`;
CREATE TABLE IF NOT EXISTS `xfrp_node_configs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `node_id` BIGINT UNSIGNED NOT NULL,
  `version` BIGINT NOT NULL COMMENT '配置版本号',
  `config_json` LONGTEXT NOT NULL COMMENT '配置内容JSON',
  `config_toml` LONGTEXT COMMENT '配置内容TOML(便于回滚)',
  `operator_id` BIGINT UNSIGNED DEFAULT NULL COMMENT '操作者用户ID',
  `operator_name` VARCHAR(64) DEFAULT '' COMMENT '操作者用户名',
  `client_ip` VARCHAR(45) DEFAULT '' COMMENT '操作来源IP',
  `apply_status` VARCHAR(32) DEFAULT 'pending' COMMENT '应用状态: pending/applied/failed/rolled_back',
  `error_message` TEXT COMMENT '失败原因',
  `applied_at` DATETIME DEFAULT NULL COMMENT '应用成功时间',
  `create_time` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_node_version` (`node_id`, `version`),
  KEY `idx_apply_status` (`apply_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='节点配置版本历史';

-- ------------------------------------------------------------
-- 5. 公共节点目录（前台展示的官方+公共节点）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `xfrp_public_nodes`;
CREATE TABLE IF NOT EXISTS `xfrp_public_nodes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(128) NOT NULL COMMENT '节点名称',
  `tag` VARCHAR(32) NOT NULL DEFAULT 'public' COMMENT '标签: official/public',
  `region` VARCHAR(64) DEFAULT '' COMMENT '区域',
  `country` VARCHAR(32) DEFAULT '' COMMENT '国家',
  -- 连接信息(脱敏展示控制由接口层处理)
  `server_addr` VARCHAR(128) NOT NULL,
  `server_port` INT NOT NULL DEFAULT 7000,
  `dashboard_url` VARCHAR(255) DEFAULT '' COMMENT '公开Dashboard URL',
  `token` VARCHAR(255) DEFAULT '' COMMENT 'frps token(可选公开)',
  -- 描述
  `description` TEXT,
  `is_free` TINYINT NOT NULL DEFAULT 1 COMMENT '0=付费 1=免费',
  `bandwidth_limit` VARCHAR(64) DEFAULT '',
  -- frp 类型: frp=官方frp / xfrp=XFrp增强版
  `frp_type` VARCHAR(16) NOT NULL DEFAULT 'frp' COMMENT 'frp=官方frp xfrp=XFrp',
  `api_base_url` VARCHAR(255) DEFAULT '' COMMENT 'xfrp: Dashboard API基址',
  `api_user` VARCHAR(128) DEFAULT '' COMMENT 'xfrp: API用户名',
  `api_password` VARCHAR(255) DEFAULT '' COMMENT 'xfrp: API密码(加密存储)',
  `node_token` VARCHAR(255) DEFAULT '' COMMENT 'xfrp: 节点令牌(加密存储)',
  `admin_secret` VARCHAR(255) DEFAULT '' COMMENT 'xfrp: Admin API签名密钥(加密存储,独立于node_token)',
  `dashboard_token` VARCHAR(255) DEFAULT '' COMMENT 'Dashboard 免密访问 token(?token= 参数)',
  `token_refresh_hours` INT NOT NULL DEFAULT 0 COMMENT 'Dashboard Token 自动刷新间隔(小时,0=禁用)',
  `token_refreshed_at` DATETIME DEFAULT NULL COMMENT '上次 Token 自动刷新时间',
  -- 配置管理（xfrp 节点：远程配置下发/回滚）
  `full_config_json` LONGTEXT COMMENT 'frps 完整配置(JSON)',
  `config_version` INT NOT NULL DEFAULT 0 COMMENT '配置版本号',
  -- 来源
  `source` VARCHAR(32) NOT NULL DEFAULT 'manual' COMMENT '来源: manual=手动 submit=社区提交',
  `submitter_id` BIGINT UNSIGNED DEFAULT NULL COMMENT '提交者用户ID(NULL=平台/管理员手动添加)',
  `submitter_name` VARCHAR(64) DEFAULT '',
  `submitter_contact` VARCHAR(255) DEFAULT '',
  `submitter_email` VARCHAR(255) DEFAULT '' COMMENT '提交者邮箱(审核结果邮件通知)',
  `submitter_ip` VARCHAR(45) DEFAULT '' COMMENT '提交者IP(限速/防滥用)',
  -- 审核状态
  `audit_status` VARCHAR(32) NOT NULL DEFAULT 'approved' COMMENT '审核状态: pending/approved/rejected',
  `audit_remark` VARCHAR(255) DEFAULT '' COMMENT '审核备注',
  `audited_by` BIGINT UNSIGNED DEFAULT NULL COMMENT '审核人ID',
  `audited_at` DATETIME DEFAULT NULL,
  -- 状态检测
  `status` VARCHAR(32) NOT NULL DEFAULT 'unknown' COMMENT '检测状态: online/offline/unknown',
  `last_check_at` DATETIME DEFAULT NULL,
  `last_heartbeat_at` DATETIME DEFAULT NULL COMMENT '最后心跳时间(xfrp 公共节点心跳上报)',
  `frps_version` VARCHAR(64) DEFAULT '' COMMENT '上报的 frps 版本',
  `check_failures` INT NOT NULL DEFAULT 0 COMMENT '连续检测失败次数(防状态抖动)',
  `proxy_count` INT DEFAULT 0 COMMENT '代理数(检测时)',
  `traffic_in` BIGINT UNSIGNED DEFAULT 0,
  `traffic_out` BIGINT UNSIGNED DEFAULT 0,
  `vhost_http_port` INT NOT NULL DEFAULT 0 COMMENT 'vhost HTTP 端口(Dashboard API 检测时获取,0=未启用)',
  `vhost_https_port` INT NOT NULL DEFAULT 0 COMMENT 'vhost HTTPS 端口(Dashboard API 检测时获取,0=未启用)',
  -- 排序与可见性
  `sort` INT NOT NULL DEFAULT 0 COMMENT '排序(越大越靠前)',
  `is_visible` TINYINT NOT NULL DEFAULT 1 COMMENT '是否前台可见',
  review_seq INTEGER NOT NULL DEFAULT 0,
  review_pending INTEGER NOT NULL DEFAULT 0,
  public_fields INTEGER NOT NULL DEFAULT 0,
  `create_time` DATETIME DEFAULT NULL,
  `update_time` DATETIME DEFAULT NULL,
  `delete_time` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_tag` (`tag`),
  KEY `idx_audit` (`audit_status`),
  KEY `idx_status` (`status`),
  KEY `idx_visible_sort` (`is_visible`, `sort`),
  KEY `idx_submitter` (`submitter_id`),
  CONSTRAINT `fk_public_nodes_submitter` FOREIGN KEY (`submitter_id`) REFERENCES `xfrp_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='公共节点目录';

-- ------------------------------------------------------------
-- 5b. 公共节点配置版本历史（xfrp 节点配置下发审计）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `xfrp_public_node_configs`;
CREATE TABLE IF NOT EXISTS `xfrp_public_node_configs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `node_id` BIGINT UNSIGNED NOT NULL COMMENT '公共节点ID',
  `version` BIGINT NOT NULL COMMENT '配置版本号',
  `config_json` LONGTEXT NOT NULL COMMENT '配置内容JSON',
  `config_toml` LONGTEXT COMMENT '配置内容TOML(便于回滚)',
  `operator_id` BIGINT UNSIGNED DEFAULT NULL COMMENT '操作者用户ID',
  `operator_name` VARCHAR(64) DEFAULT '' COMMENT '操作者用户名',
  `client_ip` VARCHAR(45) DEFAULT '' COMMENT '操作来源IP',
  `apply_status` VARCHAR(32) DEFAULT 'pending' COMMENT '应用状态: pending/applied/failed/rolled_back',
  `error_message` TEXT COMMENT '失败原因',
  `applied_at` DATETIME DEFAULT NULL COMMENT '应用成功时间',
  `create_time` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_public_node_version` (`node_id`, `version`),
  KEY `idx_apply_status` (`apply_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='公共节点配置版本历史';

-- ------------------------------------------------------------
-- 6. 审计日志表（所有敏感操作记录）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `xfrp_audit_logs`;
CREATE TABLE IF NOT EXISTS `xfrp_audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED DEFAULT NULL COMMENT '操作者用户ID',
  `user_name` VARCHAR(64) DEFAULT '' COMMENT '操作者用户名',
  `category` VARCHAR(32) NOT NULL DEFAULT 'system' COMMENT '类别: auth/node/config/public_node/user/system',
  `action` VARCHAR(64) NOT NULL COMMENT '操作: login/logout/create/update/delete/deploy/approve/reject',
  `target_type` VARCHAR(32) DEFAULT '' COMMENT '目标类型: node/public_node/user',
  `target_id` VARCHAR(64) DEFAULT '' COMMENT '目标ID',
  `description` VARCHAR(512) DEFAULT '' COMMENT '操作描述',
  `detail` TEXT COMMENT '详细变更JSON',
  `client_ip` VARCHAR(45) DEFAULT '' COMMENT '客户端IP',
  `user_agent` VARCHAR(255) DEFAULT '' COMMENT 'User-Agent',
  `status` VARCHAR(16) NOT NULL DEFAULT 'success' COMMENT '操作结果: success/failed',
  `error_message` TEXT COMMENT '失败原因',
  `create_time` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_id`),
  KEY `idx_category_action` (`category`, `action`),
  KEY `idx_target` (`target_type`, `target_id`),
  KEY `idx_create_time` (`create_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='审计日志';

-- ------------------------------------------------------------
-- 7. 邀请码表（邀请注册模式）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `xfrp_invite_codes`;
CREATE TABLE IF NOT EXISTS `xfrp_invite_codes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(64) NOT NULL COMMENT '邀请码',
  `created_by` BIGINT UNSIGNED DEFAULT NULL COMMENT '创建者用户ID',
  `created_name` VARCHAR(64) DEFAULT '' COMMENT '创建者用户名',
  `status` VARCHAR(16) NOT NULL DEFAULT 'unused' COMMENT '状态: unused/used/expired',
  `used_by` BIGINT UNSIGNED DEFAULT NULL COMMENT '使用者用户ID',
  `used_at` DATETIME DEFAULT NULL COMMENT '使用时间',
  `expires_at` DATETIME DEFAULT NULL COMMENT '过期时间(NULL=永不过期)',
  `remark` VARCHAR(255) DEFAULT '' COMMENT '备注',
  `create_time` DATETIME DEFAULT NULL,
  `update_time` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_code` (`code`),
  KEY `idx_status` (`status`),
  KEY `idx_created_by` (`created_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='邀请码';

-- ------------------------------------------------------------
-- 8. 系统设置表（key-value）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `xfrp_settings`;
CREATE TABLE IF NOT EXISTS `xfrp_settings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key` VARCHAR(64) NOT NULL COMMENT '设置键',
  `value` TEXT COMMENT '设置值',
  `description` VARCHAR(255) DEFAULT '' COMMENT '说明',
  `update_time` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_key` (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='系统设置';

-- ------------------------------------------------------------
-- 9. 异步任务队列表（批量 AI 审核 / 通知等耗时任务）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `xfrp_jobs`;
CREATE TABLE IF NOT EXISTS xfrp_public_probes (
  node_id BIGINT NOT NULL,
  checked_at BIGINT NOT NULL,
  sample_id CHAR(16) NOT NULL,
  reachable INTEGER NOT NULL,
  PRIMARY KEY (node_id, checked_at, sample_id)
);

CREATE TABLE IF NOT EXISTS xfrp_public_revisions (
  node_id BIGINT NOT NULL,
  revision INTEGER NOT NULL,
  before_json TEXT NOT NULL,
  after_json TEXT NOT NULL,
  status VARCHAR(20) NOT NULL,
  submitted_by BIGINT,
  submitted_at VARCHAR(20) NOT NULL,
  ai_json TEXT,
  reviewer VARCHAR(100),
  decided_at VARCHAR(20),
  remark TEXT,
  PRIMARY KEY (node_id, revision)
);

CREATE TABLE IF NOT EXISTS xfrp_notification_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id CHAR(32) NOT NULL,
  event_type VARCHAR(40) NOT NULL,
  node_id BIGINT NOT NULL,
  channel VARCHAR(16) NOT NULL,
  attempt_no INTEGER NOT NULL,
  destination CHAR(64) NOT NULL,
  payload_json TEXT NOT NULL,
  state VARCHAR(20) NOT NULL,
  detail VARCHAR(160) NOT NULL,
  created_at VARCHAR(20) NOT NULL,
  started_at BIGINT,
  finished_at VARCHAR(20),
  operator_name VARCHAR(100) NOT NULL,
  job_id BIGINT,
  UNIQUE (event_id, channel, attempt_no)
);

CREATE TABLE IF NOT EXISTS xfrp_rollout_groups (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE,
  node_ids TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS xfrp_rollouts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(100) NOT NULL,
  author VARCHAR(100) NOT NULL,
  created_at VARCHAR(20) NOT NULL,
  state VARCHAR(24) NOT NULL,
  revision INTEGER NOT NULL,
  context_json TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS xfrp_rollout_nodes (
  plan_id BIGINT NOT NULL,
  node_id BIGINT NOT NULL,
  record_json LONGTEXT NOT NULL,
  PRIMARY KEY (plan_id, node_id)
);

CREATE TABLE IF NOT EXISTS xfrp_ops_signals (
  signal_key VARCHAR(80) NOT NULL PRIMARY KEY,
  value_json TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS `xfrp_jobs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `queue` VARCHAR(64) NOT NULL DEFAULT 'default' COMMENT '队列名',
  `type` VARCHAR(64) NOT NULL COMMENT '任务类型: public_node_auto_audit_batch/public_node_auto_audit/notify_audit_result',
  `payload` TEXT NOT NULL COMMENT '任务参数JSON',
  recheck_key VARCHAR(64) DEFAULT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending' COMMENT '状态: pending/processing/completed/failed',
  `attempts` INT NOT NULL DEFAULT 0 COMMENT '已尝试次数',
  `max_attempts` INT NOT NULL DEFAULT 3 COMMENT '最大尝试次数',
  `result` TEXT COMMENT '执行结果/进度JSON',
  `error` TEXT COMMENT '最后失败原因',
  `available_at` DATETIME DEFAULT NULL COMMENT '最早可执行时间(延迟/重试退避)',
  `reserved_at` DATETIME DEFAULT NULL COMMENT '本次处理开始时间',
  `finished_at` DATETIME DEFAULT NULL COMMENT '完成/失败时间',
  `create_time` DATETIME DEFAULT NULL,
  `update_time` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_jobs_recheck` (`recheck_key`),
  KEY `idx_queue_status` (`queue`, `status`),
  KEY `idx_status_available` (`status`, `available_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='异步任务队列';

-- ------------------------------------------------------------
-- 初始数据：超级管理员账户
-- 安装入口负责设置初始管理员密码。
-- 首次登录后请立即修改密码！must_change_password=1 强制首次登录改密
-- ------------------------------------------------------------
INSERT IGNORE INTO `xfrp_users` (`username`, `password`, `email`, `nickname`, `role`, `status`, `must_change_password`, `create_time`, `update_time`)
VALUES (
  'admin',
  '!uninitialized',
  'admin@xfrp.local',
  '超级管理员',
  'superadmin',
  1,
  1,
  NOW(),
  NOW()
);

-- 示例：内置公共节点（与 SQLite 初始数据对齐）
INSERT IGNORE INTO `xfrp_public_nodes` (`name`, `tag`, `region`, `country`, `server_addr`, `server_port`, `dashboard_url`, `description`, `is_free`, `bandwidth_limit`, `source`, `audit_status`, `status`, `proxy_count`, `traffic_in`, `traffic_out`, `sort`, `is_visible`, `create_time`, `update_time`)
VALUES
  ('北京官方节点', 'official', '中国·北京', 'CN', 'bj.xfrp.io', 7000, 'https://bj.xfrp.io:7500', '北京官方节点，高速稳定', 1, '100Mbps', 'manual', 'approved', 'online', 42, 1073741824, 2147483648, 100, 1, NOW(), NOW()),
  ('上海官方节点', 'official', '中国·上海', 'CN', 'sh.xfrp.io', 7000, '', '上海官方节点', 1, '100Mbps', 'manual', 'approved', 'online', 38, 536870912, 1073741824, 90, 1, NOW(), NOW()),
  ('社区香港节点', 'public', '中国·香港', 'HK', 'hk-community.example.com', 7000, '', '社区维护的香港节点', 1, '50Mbps', 'submit', 'approved', 'offline', 0, 0, 0, 50, 1, NOW(), NOW()),
  ('社区新加坡节点', 'public', '新加坡', 'SG', 'sg-community.example.com', 7000, '', '社区维护的新加坡节点，适合海外加速', 0, '20Mbps', 'submit', 'approved', 'online', 15, 268435456, 536870912, 40, 1, NOW(), NOW());

-- ------------------------------------------------------------
-- 初始系统设置（与现有功能对齐）
-- ------------------------------------------------------------
INSERT IGNORE INTO `xfrp_settings` (`key`, `value`, `description`, `update_time`) VALUES
('register_mode', 'closed', '注册模式: closed=关闭 / open=开放注册 / invite=邀请注册', NOW()),
('captcha_login', '0', '登录是否开启验证码', NOW()),
('captcha_register', '0', '注册是否开启验证码', NOW()),
('totp_login', '0', '登录2FA验证开关(用户已绑定时校验)', NOW()),
('register_default_role', 'viewer', '新注册用户默认角色', NOW()),
('site_title', '', '网站标题', NOW()),
('site_url', '', '网站地址', NOW()),
('site_icp', '', 'ICP备案号(可选)', NOW()),
('site_description', '', '网站描述(可选)', NOW()),
('site_copyright', '', '版权信息(可选)', NOW()),
('site_favicon', '', '网站favicon图标路径', NOW()),
('download_base_url', '', 'xfrps发布包下载基础URL(公开安装脚本使用)', NOW()),
('ai_audit_enabled', '0', '是否开启AI审核', NOW()),
('ai_provider', 'openai', 'AI服务提供商: openai/anthropic', NOW()),
('ai_base_url', '', 'AI API基础地址', NOW()),
('ai_api_key', '', 'AI API密钥(加密存储)', NOW()),
('ai_model', '', 'AI模型名称', NOW()),
('ai_auto_apply', '0', '是否允许AI自动应用审核结论', NOW()),
('ai_auto_approve', '1', '是否允许AI自动通过', NOW()),
('ai_auto_approve_risk', 'low', '自动通过的风险等级上限: low/medium/high', NOW()),
('ai_auto_reject', '1', '是否允许AI自动拒绝', NOW()),
('ai_auto_reject_risk', 'high', '自动拒绝的风险等级下限: low/medium/high', NOW()),
('ai_temperature', '0.1', 'AI模型温度(0~2)', NOW()),
('notify_email_enabled', '0', '是否开启审核结果邮件通知', NOW()),
('smtp_host', '', 'SMTP服务器地址', NOW()),
('smtp_port', '465', 'SMTP端口', NOW()),
('smtp_username', '', 'SMTP登录用户名', NOW()),
('smtp_password', '', 'SMTP登录密码(加密存储)', NOW()),
('smtp_from_email', '', '发件人邮箱', NOW()),
('smtp_from_name', '', '发件人名称', NOW()),
('smtp_encryption', 'ssl', 'SMTP加密方式: ssl/tls/none', NOW()),
('notify_webhook_enabled', '0', '是否开启审核结果Webhook通知', NOW()),
('notify_webhook_url', '', 'Webhook通知地址', NOW()),
('cleanup_stats_retention_days', '7', '节点统计明细保留天数(0=永久保留,xfrp:cleanup)', NOW()),
('cleanup_jobs_retention_days', '7', '已结束异步任务保留天数(0=永久保留,xfrp:cleanup)', NOW()),
('cleanup_audit_retention_days', '90', '审计日志保留天数(0=永久保留,xfrp:cleanup)', NOW());

SET FOREIGN_KEY_CHECKS = 1;
