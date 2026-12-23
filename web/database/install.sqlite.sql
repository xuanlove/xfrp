-- ============================================================
-- XFrp 管理后台 SQLite 初始化脚本
-- 表前缀: xfrp_ （SQL 脚本中显式带前缀，与 ThinkPHP ORM 前缀配置一致）
-- 与 install.sql (MySQL) 表结构保持对齐
-- ============================================================

PRAGMA foreign_keys = OFF;

-- 1. 管理后台用户表
DROP TABLE IF EXISTS xfrp_users;
CREATE TABLE xfrp_users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  username TEXT NOT NULL UNIQUE,
  password TEXT NOT NULL,
  email TEXT DEFAULT '',
  nickname TEXT DEFAULT '',
  avatar TEXT DEFAULT '',
  role TEXT NOT NULL DEFAULT 'viewer',
  status INTEGER NOT NULL DEFAULT 1,
  must_change_password INTEGER NOT NULL DEFAULT 0,
  totp_secret TEXT DEFAULT '',
  totp_enabled INTEGER NOT NULL DEFAULT 0,
  recovery_codes TEXT DEFAULT NULL,
  last_login_at TEXT DEFAULT NULL,
  last_login_ip TEXT DEFAULT '',
  create_time TEXT DEFAULT NULL,
  update_time TEXT DEFAULT NULL
);

-- 2. frps 节点表
DROP TABLE IF EXISTS xfrp_nodes;
CREATE TABLE xfrp_nodes (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL UNIQUE,
  tag TEXT NOT NULL DEFAULT 'private',
  region TEXT DEFAULT '',
  country TEXT DEFAULT '',
  server_addr TEXT NOT NULL,
  server_port INTEGER NOT NULL DEFAULT 7000,
  api_base_url TEXT NOT NULL,
  api_user TEXT DEFAULT '',
  api_password_encrypted TEXT NOT NULL,
  node_token_encrypted TEXT NOT NULL,
  admin_secret_encrypted TEXT NOT NULL DEFAULT '',
  config_path TEXT DEFAULT '/etc/frps/frps.toml',
  full_config_json TEXT,
  config_version INTEGER NOT NULL DEFAULT 1,
  status TEXT NOT NULL DEFAULT 'unknown',
  frps_version TEXT DEFAULT '',
  last_heartbeat_at TEXT DEFAULT NULL,
  last_check_at TEXT DEFAULT NULL,
  check_failures INTEGER NOT NULL DEFAULT 0,
  owner_id INTEGER DEFAULT NULL,
  submitter_name TEXT DEFAULT '',
  submitter_contact TEXT DEFAULT '',
  description TEXT,
  remark TEXT,
  is_free INTEGER NOT NULL DEFAULT 1,
  bandwidth_limit TEXT DEFAULT '',
  dashboard_url TEXT DEFAULT '',
  dashboard_token TEXT DEFAULT '',
  token_refresh_hours INTEGER NOT NULL DEFAULT 0,
  token_refreshed_at TEXT DEFAULT NULL,
  is_public INTEGER NOT NULL DEFAULT 0,
  public_fields INTEGER NOT NULL DEFAULT 0,
  create_time TEXT DEFAULT NULL,
  update_time TEXT DEFAULT NULL,
  delete_time TEXT DEFAULT NULL
);
CREATE INDEX idx_nodes_tag ON xfrp_nodes(tag);
CREATE INDEX idx_nodes_status ON xfrp_nodes(status);
CREATE INDEX idx_nodes_region ON xfrp_nodes(region);
CREATE INDEX idx_nodes_owner ON xfrp_nodes(owner_id);
CREATE INDEX idx_nodes_heartbeat ON xfrp_nodes(last_heartbeat_at);

-- 3. 节点统计快照表
DROP TABLE IF EXISTS xfrp_node_stats;
CREATE TABLE xfrp_node_stats (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  node_id INTEGER NOT NULL,
  snapshot_at TEXT NOT NULL,
  frps_version TEXT DEFAULT '',
  bind_port INTEGER DEFAULT 0,
  vhost_http_port INTEGER DEFAULT 0,
  vhost_https_port INTEGER DEFAULT 0,
  kcp_bind_port INTEGER DEFAULT 0,
  quic_bind_port INTEGER DEFAULT 0,
  tcpmux_http_connect_port INTEGER DEFAULT 0,
  subdomain_host TEXT DEFAULT '',
  max_pool_count INTEGER DEFAULT 0,
  max_ports_per_client INTEGER DEFAULT 0,
  heartbeat_timeout INTEGER DEFAULT 0,
  allow_ports TEXT DEFAULT '',
  tls_force INTEGER DEFAULT 0,
  total_traffic_in INTEGER DEFAULT 0,
  total_traffic_out INTEGER DEFAULT 0,
  cur_conns INTEGER DEFAULT 0,
  client_counts INTEGER DEFAULT 0,
  proxy_type_counts TEXT,
  tcp_latency_ms INTEGER DEFAULT 0,
  api_response_ms INTEGER DEFAULT 0,
  status TEXT DEFAULT 'unknown',
  raw_server_info TEXT,
  create_time TEXT DEFAULT NULL
);
CREATE INDEX idx_node_stats_node_time ON xfrp_node_stats(node_id, snapshot_at);
CREATE INDEX idx_node_stats_snapshot ON xfrp_node_stats(snapshot_at);

-- 3.1 节点统计日聚合表（xfrp:cleanup 将过期明细聚合到本表，保留可用率历史）
DROP TABLE IF EXISTS xfrp_node_stats_daily;
CREATE TABLE xfrp_node_stats_daily (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  node_id INTEGER NOT NULL,
  stat_date TEXT NOT NULL,
  total_checks INTEGER NOT NULL DEFAULT 0,
  up_checks INTEGER NOT NULL DEFAULT 0,
  down_checks INTEGER NOT NULL DEFAULT 0,
  sum_tcp_latency INTEGER NOT NULL DEFAULT 0,
  sum_api_latency INTEGER NOT NULL DEFAULT 0
);
CREATE UNIQUE INDEX idx_node_stats_daily_node_date ON xfrp_node_stats_daily(node_id, stat_date);

-- 4. 节点配置版本历史
DROP TABLE IF EXISTS xfrp_node_configs;
CREATE TABLE xfrp_node_configs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  node_id INTEGER NOT NULL,
  version INTEGER NOT NULL,
  config_json TEXT NOT NULL,
  config_toml TEXT,
  operator_id INTEGER DEFAULT NULL,
  operator_name TEXT DEFAULT '',
  client_ip TEXT DEFAULT '',
  apply_status TEXT DEFAULT 'pending',
  error_message TEXT,
  applied_at TEXT DEFAULT NULL,
  create_time TEXT DEFAULT NULL
);
CREATE INDEX idx_node_configs_node_version ON xfrp_node_configs(node_id, version);
CREATE INDEX idx_node_configs_apply_status ON xfrp_node_configs(apply_status);

-- 5. 公共节点目录
DROP TABLE IF EXISTS xfrp_public_nodes;
CREATE TABLE xfrp_public_nodes (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name TEXT NOT NULL,
  tag TEXT NOT NULL DEFAULT 'public',
  region TEXT DEFAULT '',
  country TEXT DEFAULT '',
  server_addr TEXT NOT NULL,
  server_port INTEGER NOT NULL DEFAULT 7000,
  dashboard_url TEXT DEFAULT '',
  token TEXT DEFAULT '',
  description TEXT,
  is_free INTEGER NOT NULL DEFAULT 1,
  bandwidth_limit TEXT DEFAULT '',
  frp_type TEXT NOT NULL DEFAULT 'frp',
  api_base_url TEXT DEFAULT '',
  api_user TEXT DEFAULT '',
  api_password TEXT DEFAULT '',
  node_token TEXT DEFAULT '',
  admin_secret TEXT DEFAULT '',
  dashboard_token TEXT DEFAULT '',
  token_refresh_hours INTEGER NOT NULL DEFAULT 0,
  token_refreshed_at TEXT DEFAULT NULL,
  full_config_json TEXT DEFAULT NULL,
  config_version INTEGER NOT NULL DEFAULT 0,
  source TEXT NOT NULL DEFAULT 'manual',
  submitter_id INTEGER DEFAULT NULL REFERENCES xfrp_users(id) ON DELETE SET NULL,
  submitter_name TEXT DEFAULT '',
  submitter_contact TEXT DEFAULT '',
  submitter_email TEXT DEFAULT '',
  submitter_ip TEXT DEFAULT '',
  audit_status TEXT NOT NULL DEFAULT 'approved',
  audit_remark TEXT DEFAULT '',
  audited_by INTEGER DEFAULT NULL,
  audited_at TEXT DEFAULT NULL,
  status TEXT NOT NULL DEFAULT 'unknown',
  last_check_at TEXT DEFAULT NULL,
  last_heartbeat_at TEXT DEFAULT NULL,
  frps_version TEXT DEFAULT '',
  check_failures INTEGER NOT NULL DEFAULT 0,
  proxy_count INTEGER DEFAULT 0,
  traffic_in INTEGER DEFAULT 0,
  traffic_out INTEGER DEFAULT 0,
  vhost_http_port INTEGER NOT NULL DEFAULT 0,
  vhost_https_port INTEGER NOT NULL DEFAULT 0,
  sort INTEGER NOT NULL DEFAULT 0,
  is_visible INTEGER NOT NULL DEFAULT 1,
  review_seq INTEGER NOT NULL DEFAULT 0,
  review_pending INTEGER NOT NULL DEFAULT 0,
  public_fields INTEGER NOT NULL DEFAULT 0,
  create_time TEXT DEFAULT NULL,
  update_time TEXT DEFAULT NULL,
  delete_time TEXT DEFAULT NULL
);
CREATE INDEX idx_public_nodes_tag ON xfrp_public_nodes(tag);
CREATE INDEX idx_public_nodes_audit ON xfrp_public_nodes(audit_status);
CREATE INDEX idx_public_nodes_status ON xfrp_public_nodes(status);
CREATE INDEX idx_public_nodes_visible_sort ON xfrp_public_nodes(is_visible, sort);

-- 5.1 公共节点配置版本历史
DROP TABLE IF EXISTS xfrp_public_node_configs;
CREATE TABLE xfrp_public_node_configs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  node_id INTEGER NOT NULL,
  version INTEGER NOT NULL,
  config_json TEXT NOT NULL,
  config_toml TEXT DEFAULT NULL,
  operator_id INTEGER DEFAULT NULL,
  operator_name TEXT DEFAULT '',
  client_ip TEXT DEFAULT '',
  apply_status TEXT DEFAULT 'pending',
  error_message TEXT DEFAULT NULL,
  applied_at TEXT DEFAULT NULL,
  create_time TEXT DEFAULT NULL
);
CREATE INDEX idx_public_node_configs_version ON xfrp_public_node_configs(node_id, version);

-- 5.1 异步任务队列表
DROP TABLE IF EXISTS xfrp_jobs;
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
  id INTEGER PRIMARY KEY AUTOINCREMENT,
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
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  name VARCHAR(80) NOT NULL UNIQUE,
  node_ids TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS xfrp_rollouts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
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

CREATE TABLE xfrp_jobs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  queue TEXT NOT NULL DEFAULT 'default',
  type TEXT NOT NULL,
  payload TEXT NOT NULL,
  recheck_key VARCHAR(64) DEFAULT NULL,
  status TEXT NOT NULL DEFAULT 'pending',
  attempts INTEGER NOT NULL DEFAULT 0,
  max_attempts INTEGER NOT NULL DEFAULT 3,
  result TEXT,
  error TEXT,
  available_at TEXT DEFAULT NULL,
  reserved_at TEXT DEFAULT NULL,
  finished_at TEXT DEFAULT NULL,
  create_time TEXT DEFAULT NULL,
  update_time TEXT DEFAULT NULL
);
CREATE UNIQUE INDEX idx_jobs_recheck ON xfrp_jobs(recheck_key);
CREATE INDEX idx_jobs_queue_status ON xfrp_jobs(queue, status);
CREATE INDEX idx_jobs_status_available ON xfrp_jobs(status, available_at);

-- 6. 审计日志表
DROP TABLE IF EXISTS xfrp_audit_logs;
CREATE TABLE xfrp_audit_logs (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER DEFAULT NULL,
  user_name TEXT DEFAULT '',
  category TEXT NOT NULL DEFAULT 'system',
  action TEXT NOT NULL,
  target_type TEXT DEFAULT '',
  target_id TEXT DEFAULT '',
  description TEXT DEFAULT '',
  detail TEXT,
  client_ip TEXT DEFAULT '',
  user_agent TEXT DEFAULT '',
  status TEXT NOT NULL DEFAULT 'success',
  error_message TEXT,
  create_time TEXT DEFAULT NULL
);
CREATE INDEX idx_audit_logs_user ON xfrp_audit_logs(user_id);
CREATE INDEX idx_audit_logs_category_action ON xfrp_audit_logs(category, action);
CREATE INDEX idx_audit_logs_target ON xfrp_audit_logs(target_type, target_id);
CREATE INDEX idx_audit_logs_create_time ON xfrp_audit_logs(create_time);

-- 7. 邀请码表（邀请注册模式）
DROP TABLE IF EXISTS xfrp_invite_codes;
CREATE TABLE xfrp_invite_codes (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code TEXT NOT NULL UNIQUE,
  created_by INTEGER DEFAULT NULL,
  created_name TEXT DEFAULT '',
  status TEXT NOT NULL DEFAULT 'unused',
  used_by INTEGER DEFAULT NULL,
  used_at TEXT DEFAULT NULL,
  expires_at TEXT DEFAULT NULL,
  remark TEXT DEFAULT '',
  create_time TEXT DEFAULT NULL,
  update_time TEXT DEFAULT NULL
);
CREATE INDEX idx_invite_codes_status ON xfrp_invite_codes(status);
CREATE INDEX idx_invite_codes_created_by ON xfrp_invite_codes(created_by);

-- 8. 系统设置表（key-value）
DROP TABLE IF EXISTS xfrp_settings;
CREATE TABLE xfrp_settings (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  key TEXT NOT NULL UNIQUE,
  value TEXT,
  description TEXT DEFAULT '',
  update_time TEXT DEFAULT NULL
);

-- ============================================================
-- 初始数据
-- ============================================================

-- 安装入口负责设置初始管理员密码。
-- must_change_password=1 强制首次登录改密
INSERT OR IGNORE INTO xfrp_users (username, password, email, nickname, role, status, must_change_password, create_time, update_time)
VALUES (
  'admin',
  '!uninitialized',
  'admin@xfrp.local',
  '超级管理员',
  'superadmin',
  1,
  1,
  datetime('now'),
  datetime('now')
);

INSERT OR IGNORE INTO xfrp_public_nodes (name, tag, region, country, server_addr, server_port, dashboard_url, description, is_free, bandwidth_limit, source, audit_status, status, proxy_count, traffic_in, traffic_out, sort, is_visible, create_time, update_time)
VALUES
  ('北京官方节点', 'official', '中国·北京', 'CN', 'bj.xfrp.io', 7000, 'https://bj.xfrp.io:7500', '北京官方节点，高速稳定', 1, '100Mbps', 'manual', 'approved', 'online', 42, 1073741824, 2147483648, 100, 1, datetime('now'), datetime('now')),
  ('上海官方节点', 'official', '中国·上海', 'CN', 'sh.xfrp.io', 7000, '', '上海官方节点', 1, '100Mbps', 'manual', 'approved', 'online', 38, 536870912, 1073741824, 90, 1, datetime('now'), datetime('now')),
  ('社区香港节点', 'public', '中国·香港', 'HK', 'hk-community.example.com', 7000, '', '社区维护的香港节点', 1, '50Mbps', 'submit', 'approved', 'offline', 0, 0, 0, 50, 1, datetime('now'), datetime('now')),
  ('社区新加坡节点', 'public', '新加坡', 'SG', 'sg-community.example.com', 7000, '', '社区维护的新加坡节点，适合海外加速', 0, '20Mbps', 'submit', 'approved', 'online', 15, 268435456, 536870912, 40, 1, datetime('now'), datetime('now'));

-- 初始系统设置（与现有功能对齐）
INSERT OR IGNORE INTO xfrp_settings (key, value, description, update_time) VALUES
('register_mode', 'closed', '注册模式: closed=关闭 / open=开放注册 / invite=邀请注册', datetime('now')),
('captcha_login', '0', '登录是否开启验证码', datetime('now')),
('captcha_register', '0', '注册是否开启验证码', datetime('now')),
('totp_login', '0', '登录2FA验证开关(用户已绑定时校验)', datetime('now')),
('register_default_role', 'viewer', '新注册用户默认角色', datetime('now')),
('site_title', '', '网站标题', datetime('now')),
('site_url', '', '网站地址', datetime('now')),
('site_icp', '', 'ICP备案号(可选)', datetime('now')),
('site_description', '', '网站描述(可选)', datetime('now')),
('site_copyright', '', '版权信息(可选)', datetime('now')),
('site_favicon', '', '网站favicon图标路径', datetime('now')),
('download_base_url', '', 'xfrps发布包下载基础URL(公开安装脚本使用)', datetime('now')),
('ai_audit_enabled', '0', '是否开启AI审核', datetime('now')),
('ai_provider', 'openai', 'AI服务提供商: openai/anthropic', datetime('now')),
('ai_base_url', '', 'AI API基础地址', datetime('now')),
('ai_api_key', '', 'AI API密钥(加密存储)', datetime('now')),
('ai_model', '', 'AI模型名称', datetime('now')),
('ai_auto_apply', '0', '是否允许AI自动应用审核结论', datetime('now')),
('ai_auto_approve', '1', '是否允许AI自动通过', datetime('now')),
('ai_auto_approve_risk', 'low', '自动通过的风险等级上限: low/medium/high', datetime('now')),
('ai_auto_reject', '1', '是否允许AI自动拒绝', datetime('now')),
('ai_auto_reject_risk', 'high', '自动拒绝的风险等级下限: low/medium/high', datetime('now')),
('ai_temperature', '0.1', 'AI模型温度(0~2)', datetime('now')),
('notify_email_enabled', '0', '是否开启审核结果邮件通知', datetime('now')),
('smtp_host', '', 'SMTP服务器地址', datetime('now')),
('smtp_port', '465', 'SMTP端口', datetime('now')),
('smtp_username', '', 'SMTP登录用户名', datetime('now')),
('smtp_password', '', 'SMTP登录密码(加密存储)', datetime('now')),
('smtp_from_email', '', '发件人邮箱', datetime('now')),
('smtp_from_name', '', '发件人名称', datetime('now')),
('smtp_encryption', 'ssl', 'SMTP加密方式: ssl/tls/none', datetime('now')),
('notify_webhook_enabled', '0', '是否开启审核结果Webhook通知', datetime('now')),
('notify_webhook_url', '', 'Webhook通知地址', datetime('now')),
('cleanup_stats_retention_days', '7', '节点统计明细保留天数(0=永久保留,xfrp:cleanup)', datetime('now')),
('cleanup_jobs_retention_days', '7', '已结束异步任务保留天数(0=永久保留,xfrp:cleanup)', datetime('now')),
('cleanup_audit_retention_days', '90', '审计日志保留天数(0=永久保留,xfrp:cleanup)', datetime('now'));

PRAGMA foreign_keys = ON;
