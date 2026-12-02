// 邀请码管理 API
import { http } from './http'
import type {
  InviteCode,
  InviteCodeBatchPayload,
  InviteCodeBatchResult,
  InviteCodeStatus,
  PageResp,
} from '@/types'

// 邀请码列表查询参数
export interface InviteCodeListQuery {
  page?: number
  pageSize?: number
  status?: InviteCodeStatus
  keyword?: string
}

// 邀请码列表
export function listInviteCodes(params: InviteCodeListQuery) {
  return http.get<PageResp<InviteCode>>('/admin/invite-codes', params)
}

// 批量生成邀请码
export function batchGenerateInviteCodes(payload: InviteCodeBatchPayload) {
  return http.post<InviteCodeBatchResult>('/admin/invite-codes/batch', payload)
}

// 清理过期邀请码（标记为已过期）
export function cleanupInviteCodes() {
  return http.post<{ updated: number }>('/admin/invite-codes/cleanup')
}

// 删除邀请码
export function deleteInviteCode(id: number) {
  return http.delete<void>(`/admin/invite-codes/${id}`)
}
