// 审计日志 API
import { http } from './http'
import type { AuditLog, PageResp } from '@/types'

// 审计日志查询参数
export interface AuditLogListQuery {
  page?: number
  pageSize?: number
  category?: string
  action?: string
  user_id?: number
  target_type?: string
  target_id?: string
  date_from?: string
  date_to?: string
}

// 获取审计日志列表
export function listAuditLogs(params: AuditLogListQuery) {
  return http.get<PageResp<AuditLog>>('/admin/audit-logs', params)
}
