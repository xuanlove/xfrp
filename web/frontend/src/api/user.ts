// 用户管理 API
import { http } from './http'
import type { PageResp, User, UserRole, UserStatus } from '@/types'

// 用户列表查询参数
export interface UserListQuery {
  page?: number
  pageSize?: number
  keyword?: string
  role?: UserRole
  status?: UserStatus
}

// 用户创建/更新参数
export interface UserPayload {
  username?: string
  password?: string
  email?: string
  nickname?: string
  role?: UserRole
  status?: UserStatus
}

// 获取用户列表
export function listUsers(params: UserListQuery) {
  return http.get<PageResp<User>>('/admin/users', params)
}

// 创建用户
export function createUser(payload: UserPayload) {
  return http.post<User>('/admin/users', payload)
}

// 获取用户详情
export function getUser(id: number) {
  return http.get<User>(`/admin/users/${id}`)
}

// 更新用户
export function updateUser(id: number, payload: UserPayload) {
  return http.put<User>(`/admin/users/${id}`, payload)
}

// 保留现有 DELETE 接口，服务端只将账号置为禁用。
export function disableUser(id: number) {
  return http.delete<void>(`/admin/users/${id}`)
}
