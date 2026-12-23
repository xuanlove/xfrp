// 前台公开页 API 封装
// 公共节点列表/详情无需鉴权；提交接口需登录
// S5：登录态由后端 httpOnly Cookie 携带（credentials），不再发送
// Authorization 头；请求带 X-Requested-With 头（Cookie 认证的写
// 接口 CSRF 校验需要）

import type { ApiResp, PageResp } from '../types'

// 前台公共节点类型（完整公布连接信息）
interface ProbeWindow {
  samples: number
  passed: number
  expected: number
  covered: number
  reachability: number | null
  coverage: number
}
export interface DirectoryQuality {
  state: 'disabled' | 'new' | 'stale' | 'sparse' | 'checking' | 'offline' | 'unstable' | 'recent'
  interval_minutes: number
  last_check_at: string | null
  day: ProbeWindow
  week: ProbeWindow
}

export interface PublicNodeItem {
  quality: DirectoryQuality
  id: number
  name: string
  tag: 'official' | 'public'
  tag_text: string
  region: string
  country: string
  status: 'online' | 'offline' | 'unknown'
  status_text: string
  proxy_count?: number
  traffic_in?: number
  traffic_out?: number
  // vhost 端口（来源于 frps Dashboard API 检测，0/未定义=未启用）
  vhost_http_port?: number
  vhost_https_port?: number
  is_free: boolean
  bandwidth_limit: string
  description: string
  dashboard_url: string
  dashboard_token?: string
  // 连接信息
  server_addr: string
  server_port: number
  token: string
  has_token: boolean
  frp_type: 'frp' | 'xfrp'
  frp_type_text: string
}

export interface PublicNodeListQuery {
  page?: number
  page_size?: number
  keyword?: string
  tag?: 'official' | 'public'
  region?: string
  status?: 'online' | 'offline' | 'recent'
}

// 自营节点（后台节点管理中标记公开显示的节点）
export interface FeaturedNodeItem {
  id: number
  name: string
  tag: 'official' | 'public' | 'private'
  region: string
  country: string
  status: 'healthy' | 'degraded' | 'down' | 'unknown'
  description: string
  is_free: boolean
  bandwidth_limit: string
  dashboard_url: string
  dashboard_token: string
  frps_version: string
  // frpc 连接配置信息
  connect: {
    server_addr: string
    server_port: number
    token: string
    auth_method: string
    tls: boolean
    tcp_mux: boolean
  }
  // 最新状态快照
  stats: {
    client_counts: number
    total_traffic_in: number
    total_traffic_out: number
    cur_conns: number
    proxy_type_counts: Record<string, number>
    snapshot_at: string
  } | null
}

// 登录结果（对应后台 /admin/auth/login 响应）
// 无 2FA 时返回 token+user；启用 2FA 时返回 requires_totp=true
export interface LoginResult {
  token?: string
  expires_in: number
  requires_totp?: boolean
  totp_token?: string
  user?: {
    id: number
    username: string
    email: string
    nickname: string
    role: string
    role_text: string
  }
}

// 构建查询字符串
function buildQueryString(params: Record<string, any>): string {
  if (!params) return ''
  const parts: string[] = []
  Object.keys(params).forEach((key) => {
    const v = params[key]
    if (v === undefined || v === null || v === '') return
    parts.push(`${encodeURIComponent(key)}=${encodeURIComponent(String(v))}`)
  })
  return parts.length ? `?${parts.join('&')}` : ''
}

// 核心请求方法（公开接口无需登录；登录后由 Cookie 携带身份）
async function request<T = any>(
  url: string,
  options: { method?: string; body?: any; acceptExpiredSession?: boolean } = {}
): Promise<T> {
  const { method = 'GET', body, acceptExpiredSession = false } = options
  const headers: Record<string, string> = {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  }

  let reqBody: BodyInit | undefined
  if (body !== undefined && body !== null) {
    headers['Content-Type'] = 'application/json'
    reqBody = JSON.stringify(body)
  }

  let resp: Response
  try {
    resp = await fetch(url, {
      method,
      headers,
      body: reqBody,
      cache: 'no-store',
      credentials: 'same-origin',
    })
  } catch {
    throw new Error('网络请求失败，请检查网络连接')
  }

  let data: ApiResp<T>
  try {
    data = (await resp.json()) as ApiResp<T>
  } catch {
    throw new Error(`服务端响应解析失败（HTTP ${resp.status}）`)
  }

  if (data.code !== 0 && !(acceptExpiredSession && resp.status === 401 && data.code === 401)) {
    throw new Error(data.msg || '请求失败')
  }
  return data.data
}

// 获取公共节点列表
export function listPublicNodes(params: PublicNodeListQuery) {
  const qs = buildQueryString(params as Record<string, any>)
  return request<PageResp<PublicNodeItem>>(`/api/public/nodes${qs}`)
}

// 获取公共节点详情
export function getPublicNode(id: number) {
  return request<PublicNodeItem>(`/api/public/nodes/${id}`)
}

// 获取精选节点（后台节点管理中标记公开显示的节点）
export function listFeaturedNodes() {
  return request<FeaturedNodeItem[]>('/api/public/nodes/featured')
}

// 登录（复用后台 /admin/auth/login 接口，系统开启验证码时携带验证码）
export function login(
  username: string,
  password: string,
  captchaKey?: string,
  captchaCode?: string
) {
  const body: Record<string, string> = { username, password }
  if (captchaKey && captchaCode) {
    body.captcha_key = captchaKey
    body.captcha_code = captchaCode
  }
  return request<LoginResult>('/admin/auth/login', {
    method: 'POST',
    body,
  })
}

// 与管理端共用退出接口，撤销会话并由服务端清除 Cookie
export function logout() {
  return request<void>('/admin/auth/logout', { method: 'POST', acceptExpiredSession: true })
}

// 图形验证码响应
export interface CaptchaResult {
  key: string
  img: string
}

// 获取图形验证码
export function getCaptcha() {
  return request<CaptchaResult>('/api/auth/captcha')
}

// 公开系统设置（含网站信息）
export interface PublicSettings {
  register_mode: string
  captcha_login: string
  captcha_register: string
  totp_login: string
  site_title: string
  site_url: string
  site_icp: string
  site_description: string
  site_copyright: string
  site_favicon: string
  download_base_url: string
}

// 获取公开系统设置
export function fetchPublicSettings() {
  return request<PublicSettings>('/api/auth/settings')
}

// 注册请求载荷（对应后端 /api/auth/register）
export interface RegisterPayload {
  username: string
  password: string
  email?: string
  nickname?: string
  captcha_key?: string
  captcha_code?: string
  invite_code?: string
}

// 用户注册（公开接口，按 register_mode 开关：closed/open/invite）
export function register(payload: RegisterPayload) {
  return request<{ id: number; username: string }>('/api/auth/register', {
    method: 'POST',
    body: payload,
  })
}
