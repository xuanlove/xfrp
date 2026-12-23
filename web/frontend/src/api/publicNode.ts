// 公共节点 API
import { http } from './http'
import type { NodeCheckResult } from '@/types'
import type {
  AiAuditBatchEnqueueResult,
  AiAuditResult,
  AuditStatus,
  ConfigHistory,
  NodeConfig,
  NodeRefreshTokenResult,
  PageResp,
  PublicNode,
} from '@/types'

// 公共节点列表查询参数
export interface PublicNodeListQuery {
  page?: number
  pageSize?: number
  keyword?: string
  tag?: 'official' | 'public'
  audit_status?: AuditStatus
  status?: 'online' | 'offline' | 'unknown'
  region?: string
}

// 公共节点创建/更新参数
export interface PublicNodePayload {
  public_fields?: number
  is_visible?: boolean
  name: string
  tag: 'official' | 'public'
  region: string
  country: string
  server_addr: string
  server_port: number
  dashboard_url?: string
  description?: string
  is_free?: boolean
  bandwidth_limit?: string
  token?: string
  // frp 类型
  frp_type?: 'frp' | 'xfrp'
  // xfrp 专属字段
  api_base_url?: string
  api_user?: string
  api_password?: string
  node_token?: string
  admin_secret?: string
  // Dashboard Token 及自动刷新
  dashboard_token?: string
  token_refresh_hours?: number
}

export function checkAllPublicNodes() {
  return http.post<{ job_id: number | null; total: number }>('/admin/public-nodes/check-all')
}

// 获取公共节点列表
export function listPublicNodes(params: PublicNodeListQuery) {
  return http.get<PageResp<PublicNode>>('/admin/public-nodes', params)
}

// 创建公共节点
export function createPublicNode(payload: PublicNodePayload) {
  return http.post<PublicNode>('/admin/public-nodes', payload)
}

// 获取公共节点详情
export function getPublicNode(id: number) {
  return http.get<PublicNode>(`/admin/public-nodes/${id}`)
}

// 更新公共节点
export function updatePublicNode(id: number, payload: Partial<PublicNodePayload>) {
  return http.put<PublicNode>(`/admin/public-nodes/${id}`, payload)
}

// 删除公共节点
export function deletePublicNode(id: number) {
  return http.delete<void>(`/admin/public-nodes/${id}`)
}

// 获取待审核公共节点（分页接口，返回 {items, total, ...}）
export function getPendingPublicNodes(params?: { page?: number; pageSize?: number }) {
  return http.get<PageResp<PublicNode>>('/admin/public-nodes/pending', params)
}

// 审核通过
export function approvePublicNode(id: number, revision: number, auditRemark?: string) {
  return http.post<PublicNode>(`/admin/public-nodes/${id}/approve`, {
    revision, audit_remark: auditRemark,
  })
}

// 审核拒绝
export function rejectPublicNode(id: number, revision: number, auditRemark: string) {
  return http.post<PublicNode>(`/admin/public-nodes/${id}/reject`, {
    revision, audit_remark: auditRemark,
  })
}

// 检测公共节点连通性
export function checkPublicNode(id: number) {
  return http.post<NodeCheckResult>(
    `/admin/public-nodes/${id}/check`
  )
}

// 手动刷新公共节点 Dashboard Token（仅 xfrp 节点，新 Token 立即对外发布）
export function refreshPublicNodeToken(id: number) {
  return http.post<NodeRefreshTokenResult>(`/admin/public-nodes/${id}/refresh-token`)
}

// AI 审核公共节点（autoApply=true 时自动通过/拒绝，直接改变状态）
export function aiAuditPublicNode(id: number, revision: number, autoApply = false) {
  return http.post<AiAuditResult>(`/admin/public-nodes/${id}/ai-audit`, {
    revision, auto_apply: autoApply,
  })
}

// 批量 AI 自动审核（入队异步执行，返回任务 ID，通过 /admin/jobs/:id 轮询进度）
export function aiAuditBatchPublicNodes() {
  return http.post<AiAuditBatchEnqueueResult>('/admin/public-nodes/ai-audit-batch')
}

// ========== 公共节点配置管理（与自营节点 nodeConfig 对齐） ==========

// 读取公共节点配置
export function getPublicNodeConfig(id: number) {
  return http.get<{ config: NodeConfig; config_version: number }>(
    `/admin/public-nodes/${id}/config`
  )
}

// 更新（下发）公共节点配置
export function updatePublicNodeConfig(id: number, config: NodeConfig, baseVersion: number) {
  return http.put<{
    config_version: number
    apply_status?: string
    restart_triggered?: boolean
    restart_changed?: string[]
    restart_error?: string
  }>(`/admin/public-nodes/${id}/config`, {
    config,
    base_version: baseVersion,
  })
}

// 校验公共节点配置
export function validatePublicNodeConfig(id: number, config: NodeConfig) {
  return http.post<{ valid: boolean; errors?: string[] }>(
    `/admin/public-nodes/${id}/config/validate`,
    { config }
  )
}

// 强制 reload 公共节点配置
export function reloadPublicNodeConfig(id: number) {
  return http.post<{ message?: string }>(`/admin/public-nodes/${id}/config/reload`)
}

// 获取公共节点配置历史
export function getPublicNodeConfigHistory(
  id: number,
  params: { page?: number; pageSize?: number }
) {
  return http.get<PageResp<ConfigHistory>>(
    `/admin/public-nodes/${id}/config/history`,
    params
  )
}

// 回滚公共节点配置
export function rollbackPublicNodeConfig(id: number, version: number) {
  return http.post<{ config_version: number; apply_status: string; restart_error?: string }>(
    `/admin/public-nodes/${id}/config/rollback`,
    { version }
  )
}
