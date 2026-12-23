// 异步任务队列 API
import { http } from './http'
import type { Job, PageResp } from '@/types'

// 任务列表查询参数
export interface JobListQuery {
  node_id?: string
  scope?: string
  from?: string
  to?: string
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

export function recheckJob(id: number, node_id: number) {
  return http.post<{ job_id: number; existing: boolean }>(`/admin/jobs/${id}/recheck`, { node_id })
}

export interface OperationsReport {
  now: number
  php: string
  missing: string[]
  database: string
  migration: boolean
  runtime: string
  cli: { at: number; runtime: string; php: string } | null
  worker: { at: number | null; state: string; limit: number; due: number; wait: number; stats: Record<string, number> }
  schedules: { name: string; state: string; start?: number; end?: number; interval: number; success?: number; exit?: number }[]
}

export function operations() {
  return http.get<OperationsReport>('/admin/operations')
}
