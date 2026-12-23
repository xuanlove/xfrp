// XFrp 管理后台类型定义

// 统一响应格式
export interface ApiResp<T = any> {
  code: number
  msg: string
  data: T
}

// 分页响应
export interface PageResp<T> {
  items: T[]
  total: number
  page: number
  pageSize: number
}

// 用户角色
export type UserRole = 'superadmin' | 'admin' | 'operator' | 'viewer'

// 用户状态：0=禁用 1=启用
export type UserStatus = 0 | 1

// 用户对象
export interface User {
  id: number
  username: string
  email: string
  nickname: string
  avatar?: string
  role: UserRole
  role_text?: string
  status: UserStatus
  status_text?: string
  last_login_at: string | null
  last_login_ip?: string
  create_time: string
  update_time: string
  must_change_password?: boolean
  totp_enabled?: 0 | 1
  recovery_codes_remaining?: number
}

// 登录响应（第一步成功且无需 2FA 时返回）
export interface LoginResult {
  token: string
  expires_in: number
  user: User
}

// 登录响应（系统开启 2FA 且用户已绑定时返回，需进入第二步）
export interface LoginTotpRequired {
  requires_totp: true
  totp_token: string
  expires_in: number
}

// 登录接口联合响应
export type LoginResp = LoginResult | LoginTotpRequired

// 节点标签
export type NodeTag = 'official' | 'public' | 'private'

// 节点状态
export type NodeStatus = 'healthy' | 'degraded' | 'down' | 'unknown'

// 节点对象
export interface Node {
  id: number
  name: string
  tag: NodeTag
  tag_text: string
  region: string
  country: string
  server_addr: string
  server_port: number
  api_base_url: string
  api_user: string
  has_api_password: boolean
  has_node_token: boolean
  has_admin_secret: boolean
  config_path: string
  config_version: number
  status: NodeStatus
  status_text: string
  frps_version: string
  last_heartbeat_at: string | null
  last_check_at: string | null
  owner_id: number | null
  description: string
  is_free: boolean
  bandwidth_limit: string
  dashboard_url: string
  dashboard_token: string
  token_refresh_hours: number
  token_refreshed_at: string | null
  is_public: boolean
  has_auth_token?: boolean
  heartbeat_stale?: boolean
  has_dashboard_token?: boolean
  public_fields: number
  last_probe?: { at: number; tcp: boolean; api: boolean; verified: boolean; detail: string } | null
  reported_versions?: { at: number; saved: number; applied: number } | null
  create_time: string
  update_time: string
  // 一键安装命令（后端根据节点信息生成）
  install_command?: string
}

// 节点检测响应
export interface NodeCheckResult {
  status: NodeStatus | 'online' | 'offline'
  raw_status?: NodeStatus
  tcp: { ok: boolean; latency_ms: number }
  api: { ok: boolean; response_ms: number; error?: string }
  frp_check?: { method: string | null; is_frp: boolean | null; detail: string } | null
}

export type DeploymentState = 'pending' | 'applied' | 'failed' | 'rolled_back'

export interface ConfigDeploymentStatus {
  platform_version: number | null
  published_version?: number | null
  rejected_version?: number | null
  confirmed_version: number | null
  confirmed_at: string | null
  last_heartbeat_at: string | null
  last_check_at: string | null
  latest: {
    version: number
    status: DeploymentState
    operator: string | null
    created_at: string | null
    has_error: boolean
  } | null
}

// 全部节点巡检入队结果（异步任务化）
export interface NodeCheckAllEnqueueResult {
  job_id: number | null
  total_nodes: number
}

// 手动刷新 Dashboard Token 结果
export interface NodeRefreshTokenResult {
  id: number
  name: string
  old_token_len: number
  new_token_len: number
  refreshed_at: string
}

// 节点可用率统计项
export interface NodeUptimeInfo {
  node_id: number
  name: string
  tag: NodeTag
  region: string
  status: NodeStatus
  total_checks: number
  up_checks: number
  down_checks: number
  uptime_percent: number | null
  avg_tcp_latency_ms: number | null
  avg_api_response_ms: number | null
  last_check_at: string | null
}

// 单节点可用率详情
export interface NodeUptime extends Pick<NodeUptimeInfo, 'total_checks' | 'up_checks' | 'down_checks' | 'uptime_percent' | 'avg_tcp_latency_ms' | 'avg_api_response_ms'> {
  node_id: number
  time_range: TimeRange
  since: string
}

// 节点可用率总览
export interface NodeUptimeSummary {
  time_range: TimeRange
  since: string
  average_uptime: number | null
  nodes: NodeUptimeInfo[]
}

// frps 服务端信息（透传 /api/v2/system/info）
export interface ServerInfo {
  version: string
  bindPort?: number
  kcpBindPort?: number
  quicBindPort?: number
  vhostHTTPPort?: number
  vhostHTTPSPort?: number
  tcpmuxHTTPConnectPort?: number
  bindAddr?: string
  proxyBindAddr?: string
  subDomainHost?: string
  tcpMux?: boolean
  totalTrafficIn?: number
  totalTrafficOut?: number
  curConns?: number
  clientCounts?: number
  proxyTypeCount?: Record<string, number>
  [key: string]: any
}

// 客户端信息
export interface NodeClient {
  id: string
  user?: string
  privilege_key?: string
  proxy_count: number
  ip?: string
  version?: string
  heartbeat?: string
  online: boolean
  [key: string]: any
}

// 代理信息
export interface NodeProxy {
  id: string
  type: string
  name: string
  status: string
  client_ip?: string
  remote_addr?: string
  traffic_in?: number
  traffic_out?: number
  history?: any[]
  [key: string]: any
}

// 节点统计点
export interface NodeStat {
  id?: number
  node_id: number
  snapshot_at: string
  create_time?: string
  bind_port?: number
  vhost_http_port?: number
  vhost_https_port?: number
  kcp_bind_port?: number
  quic_bind_port?: number
  tcpmux_http_connect_port?: number
  max_pool_count?: number
  max_ports_per_client?: number
  heartbeat_timeout?: number
  tls_force?: number
  total_traffic_in: number
  total_traffic_out: number
  cur_conns: number
  client_counts: number
  tcp_latency_ms?: number
  api_response_ms?: number
  proxy_type_counts?: Record<string, number>
  [key: string]: any
}

// 时间范围
export type TimeRange = '1h' | '24h' | '7d' | '30d'

// frps ServerConfig 结构（节点配置）
export interface NodeConfig {
  auth?: {
    method?: 'token' | 'oidc'
    token?: string
    additionalScopes?: string[]
    oidc?: {
      issuer?: string
      audience?: string
      skipExpiryCheck?: boolean
      skipIssuerCheck?: boolean
    }
  }
  log?: {
    to?: 'console' | 'file'
    level?: 'trace' | 'debug' | 'info' | 'warn' | 'error'
    maxDays?: number
    disablePrintColor?: boolean
  }
  transport?: {
    tcpMux?: boolean
    tcpMuxKeepaliveInterval?: number
    tcpKeepalive?: number
    maxPoolCount?: number
    heartbeatTimeout?: number
    quic?: {
      keepalivePeriod?: number
      maxIdleTimeout?: number
      maxIncomingStreams?: number
    }
    tls?: {
      force?: boolean
      certFile?: string
      keyFile?: string
      trustedCaFile?: string
      serverName?: string
    }
  }
  webServer?: {
    addr?: string
    port?: number
    user?: string
    password?: string
    assetsDir?: string
    pprofEnable?: boolean
  }
  maxPortsPerClient?: number
  userConnTimeout?: number
  udpPacketSize?: number
  natholeAnalysisDataReserveHours?: number
  allowPorts?: string | { single?: number; start?: number; end?: number }[]
  custom404Page?: string
  enablePrometheus?: boolean
  vhostHTTPTimeout?: number
  subDomainHost?: string
  detailedErrorsToClient?: boolean
  sshTunnelGateway?: {
    bindPort?: number
    privateKeyFile?: string
    autoGenPrivateKeyPath?: string
    authorizedKeysFile?: string
  }
  // 只读白名单字段
  bindAddr?: string
  bindPort?: number
  kcpBindPort?: number
  quicBindPort?: number
  tcpmuxHTTPConnectPort?: number
  proxyBindAddr?: string
  // vhost 监听端口（已放开可编辑，0=禁用/未提供，修改后需重启 frps）
  vhostHTTPPort?: number
  vhostHTTPSPort?: number
  [key: string]: any
}

// 节点配置响应
export interface NodeConfigResp {
  config: NodeConfig
  config_version: number
}

// 配置历史项
export interface ConfigHistory {
  version: number
  apply_status: DeploymentState
  applied_at?: string | null
  config: NodeConfig
  operator_id: number
  operator_name?: string
  create_time: string
  remark?: string
}

// 公共节点审核状态
export type AuditStatus = 'pending' | 'approved' | 'rejected'

// 公共节点
export interface DirectoryRevision {
  revision: number
  status: 'approved' | 'pending' | 'rejected' | 'withdrawn'
  submitted_at: string
  decided_at?: string
  reviewer?: string
  remark?: string
  before: Record<string,string|number>
  after: Record<string,string|number>
  ai?: { approve: boolean | null; reason: string; risk_level: string }
}

export interface PublicNode {
  review_seq: number
  review_pending: number
  revisions?: DirectoryRevision[]
  is_visible: number
  public_fields: number
  id: number
  name: string
  tag: 'official' | 'public'
  region: string
  country: string
  server_addr: string
  server_port: number
  dashboard_url: string
  description: string
  is_free: boolean
  bandwidth_limit: string
  has_token: boolean
  // frp 类型: frp=官方frp / xfrp=XFrp
  frp_type: 'frp' | 'xfrp'
  frp_type_text?: string
  // xfrp 专属字段
  api_base_url: string
  api_user: string
  has_api_password: boolean
  has_node_token: boolean
  has_admin_secret: boolean
  // Dashboard Token（明文发布，仅 xfrp 节点配置）
  dashboard_token: string
  has_dashboard_token: boolean
  // Token 自动刷新（0=禁用，N=每 N 小时自动刷新）
  token_refresh_hours: number
  token_refreshed_at?: string
  audit_status: AuditStatus
  audit_remark?: string
  status: 'online' | 'offline' | 'unknown'
  proxy_count?: number
  traffic_in?: number
  traffic_out?: number
  submitter_id?: number | null
  submitter_name?: string
  submitter_contact?: string
  submitter_email?: string
  source?: string
  create_time: string
  update_time: string
  // xfrp 类型节点的一键安装命令（仅详情接口返回）
  install_command?: string
}

// 审计日志
export interface AuditLog {
  id: number
  user_id: number
  user_name: string
  category: string
  action: string
  target_type: string
  target_id?: string | number
  target_name?: string
  description: string
  status: 'success' | 'failed'
  client_ip?: string
  user_agent?: string
  create_time: string
}

// 仪表盘统计
export interface DashboardStats {
  total_nodes: number
  nodes_by_tag: { official: number; public: number; private: number }
  online_nodes: number
  total_public_nodes: number
  today_audit_logs: number
}

// ------------------------------------------------------------
// 注册模式：closed=关闭 / open=开放注册 / invite=邀请注册
// ------------------------------------------------------------
export type RegisterMode = 'closed' | 'open' | 'invite'

// 公开系统设置（前台登录/注册页可读取）
export interface PublicSettings {
  register_mode: RegisterMode
  captcha_login: string // '0' / '1'
  captcha_register: string // '0' / '1'
  totp_login: string // '0' / '1'
}

// 图形验证码响应
export interface CaptchaResult {
  key: string
  img: string // data:image/png;base64,...
}

// 注册请求
export interface RegisterPayload {
  username: string
  password: string
  email?: string
  nickname?: string
  captcha_key?: string
  captcha_code?: string
  invite_code?: string
}

// 2FA 绑定 setup 响应
export interface TotpSetupResult {
  secret: string
  uri: string // otpauth://totp/...
  account: string
}

// 2FA 绑定确认响应：一次性恢复码（仅此一次返回，丢失只能解绑重绑）
export interface TotpConfirmResult {
  recovery_codes: string[]
}

// 邀请码状态
export type InviteCodeStatus = 'unused' | 'used' | 'expired'

// 邀请码对象
export interface InviteCode {
  id: number
  code: string
  created_by: number | null
  created_name: string
  status: InviteCodeStatus
  status_text?: string
  used_by: number | null
  used_at: string | null
  expires_at: string | null
  remark: string
  create_time: string
  update_time: string
  is_expired?: boolean
}

// 邀请码批量生成请求
export interface InviteCodeBatchPayload {
  count: number
  ttl: number // 秒，0=永久
  remark?: string
}

// 邀请码批量生成响应
export interface InviteCodeBatchResult {
  codes: string[]
  count: number
}

// 系统设置项（管理端）
export interface SettingItem {
  key: string
  value: string
  description: string
  has_ai_api_key?: boolean
  has_smtp_password?: boolean
}

// 系统设置更新请求
export interface SettingUpdatePayload {
  register_mode?: RegisterMode
  captcha_login?: string | number | boolean
  captcha_register?: string | number | boolean
  totp_login?: string | number | boolean
  register_default_role?: 'viewer' | 'operator'
  site_title?: string
  site_url?: string
  site_icp?: string
  site_description?: string
  site_copyright?: string
  download_base_url?: string
  ai_audit_enabled?: string | number | boolean
  ai_provider?: 'openai' | 'anthropic'
  ai_base_url?: string
  ai_api_key?: string
  ai_model?: string
  ai_auto_apply?: string | number | boolean
  ai_auto_approve?: string | number | boolean
  ai_auto_approve_risk?: 'low' | 'medium' | 'high'
  ai_auto_reject?: string | number | boolean
  ai_auto_reject_risk?: 'low' | 'medium' | 'high'
  ai_temperature?: string | number
  notify_email_enabled?: string | number | boolean
  smtp_host?: string
  smtp_port?: string | number
  smtp_username?: string
  smtp_password?: string
  smtp_from_email?: string
  smtp_from_name?: string
  smtp_encryption?: 'ssl' | 'tls' | 'none'
  notify_webhook_enabled?: string | number | boolean
  notify_webhook_url?: string
  monitor_enabled?: string | number | boolean
  monitor_interval_minutes?: string | number
  monitor_failure_threshold?: string | number
  monitor_notify_enabled?: string | number | boolean
}

// 系统设置全部值（与后端 key-value 对应）
export interface SettingValues {
  register_mode: RegisterMode
  captcha_login: string
  captcha_register: string
  totp_login: string
  register_default_role: 'viewer' | 'operator'
  site_title: string
  site_url: string
  site_icp: string
  site_description: string
  site_copyright: string
  ai_audit_enabled: string
  ai_provider: 'openai' | 'anthropic'
  ai_base_url: string
  ai_api_key: string
  ai_model: string
}

// AI 审核结果
export interface AiAuditResult {
  enabled: boolean
  message?: string
  error?: string
  applied?: boolean
  new_status?: 'approved' | 'rejected' | null
  action?: 'approve' | 'reject' | null
  notify?: {
    email?: { ok: boolean; error?: string } | null
    webhook?: { ok: boolean; error?: string; response?: string } | null
  } | null
  verify?: {
    type: 'frp' | 'xfrp'
    tcp: { ok: boolean; latency_ms: number }
    api?: { ok: boolean; response_ms: number; error: string } | null
  }
  ai?: {
    approve: boolean | null
    reason: string
    risk_level?: string
    raw?: string
  }
}

// AI 接口连接测试结果
export interface AiTestResult {
  ok: boolean
  latency_ms: number
  reply?: string
  error?: string
}

// AI 批量自动审核结果
export interface AiAuditBatchResult {
  total: number
  approved: number
  rejected: number
  skipped: number
  failed: number
  message?: string
  items: {
    id: number
    name: string
    status: 'approved' | 'rejected' | 'skipped' | 'failed'
    action: 'approve' | 'reject' | null
    error: string | null
  }[]
}

// 批量 AI 审核入队结果（异步任务化）
export interface AiAuditBatchEnqueueResult {
  job_id: number | null
  total_pending: number
}

// 异步任务状态
export type JobStatus = 'pending' | 'processing' | 'completed' | 'failed'

// 异步任务
export interface Job {
  id: number
  queue: string
  type: string
  operator: string
  node_id: number
  parent_id: number
  status: JobStatus
  status_text?: string
  attempts: number
  max_attempts: number
  result: Record<string, any> | null
  error: string | null
  available_at: string | null
  reserved_at: string | null
  finished_at: string | null
  create_time: string | null
  update_time: string | null
}
