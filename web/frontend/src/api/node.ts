// 节点管理 API
import { http } from './http'
import type {
  Node,
  NodeCheckAllEnqueueResult,
  NodeCheckResult,
  NodeClient,
  NodeProxy,
  NodeRefreshTokenResult,
  NodeStat,
  NodeStatus,
  NodeTag,
  NodeUptime,
  NodeUptimeSummary,
  PageResp,
  ServerInfo,
  TimeRange,
} from '@/types'

// 节点列表查询参数
export interface NodeListQuery {
  page?: number
  pageSize?: number
  keyword?: string
  tag?: NodeTag
  status?: NodeStatus
  region?: string
}

// 节点创建/更新参数
export interface NodePayload {
  name: string
  tag: NodeTag
  region: string
  country: string
  server_addr: string
  server_port: number
  api_base_url: string
  api_user: string
  api_password?: string
  node_token?: string
  admin_secret?: string
  auth_token?: string
  description?: string
  is_free?: boolean
  bandwidth_limit?: string
  dashboard_url?: string
  dashboard_token?: string
  token_refresh_hours?: number
  is_public?: boolean
  public_fields?: number
}

// 获取节点列表
export function listNodes(params: NodeListQuery) {
  return http.get<PageResp<Node>>('/admin/nodes', params)
}

// 创建节点
export function createNode(payload: NodePayload) {
  return http.post<Node>('/admin/nodes', payload)
}

// 获取节点详情
export function getNode(id: number) {
  return http.get<Node>(`/admin/nodes/${id}`)
}

// 更新节点
export function updateNode(id: number, payload: Partial<NodePayload>) {
  return http.put<Node>(`/admin/nodes/${id}`, payload)
}

// 删除节点
export function deleteNode(id: number) {
  return http.delete<void>(`/admin/nodes/${id}`)
}

// 触发节点健康检测
export function checkNode(id: number) {
  return http.post<NodeCheckResult>(`/admin/nodes/${id}/check`)
}

// 手动刷新节点 Dashboard Token（frps 下次心跳时自动热加载新 Token）
export function refreshNodeToken(id: number) {
  return http.post<NodeRefreshTokenResult>(`/admin/nodes/${id}/refresh-token`)
}

// 触发全部节点健康巡检（入队异步执行，返回任务 ID，通过 /admin/jobs/:id 轮询进度）
export function checkAllNodes() {
  return http.post<NodeCheckAllEnqueueResult>('/admin/nodes/check-all')
}

// 节点可用率总览
export function getUptimeSummary(timeRange: TimeRange = '24h') {
  return http.get<NodeUptimeSummary>('/admin/nodes/uptime-summary', { time_range: timeRange })
}

// 单节点可用率
export function getNodeUptime(id: number, timeRange: TimeRange = '24h') {
  return http.get<NodeUptime>(`/admin/nodes/${id}/uptime`, { time_range: timeRange })
}

// 获取节点 frps 服务端信息
export function getNodeServerInfo(id: number) {
  return http.get<ServerInfo>(`/admin/nodes/${id}/server-info`)
}

// 获取节点客户端列表
export function getNodeClients(id: number, params: { page?: number; pageSize?: number }) {
  return http.get<PageResp<NodeClient>>(`/admin/nodes/${id}/clients`, params)
}

// 获取节点代理列表
export function getNodeProxies(id: number, params: { page?: number; pageSize?: number }) {
  return http.get<PageResp<NodeProxy>>(`/admin/nodes/${id}/proxies`, params)
}

// 获取节点历史统计
export function getNodeStats(id: number, timeRange: TimeRange = '24h') {
  return http.get<NodeStat[]>(`/admin/nodes/${id}/stats`, { time_range: timeRange })
}
