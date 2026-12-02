// 异步任务队列 API
import { http } from './http'
import type { Job, PageResp } from '@/types'

// 任务列表查询参数
export interface JobListQuery {
  status?: string
  type?: string
  keyword?: string
  page?: number
  pageSize?: number
}

// 任务列表响应（附带队列统计）
export interface JobListResp extends PageResp<Job> {
  stats: Record<string, number>
}

// 任务列表
export function listJobs(params: JobListQuery) {
  return http.get<JobListResp>('/admin/jobs', params)
}

// 任务详情（含进度 result）
export function getJob(id: number) {
  return http.get<Job>(`/admin/jobs/${id}`)
}
