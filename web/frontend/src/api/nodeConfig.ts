// 节点配置 API
import { http } from './http'
import type { ConfigDeploymentStatus, ConfigHistory, NodeConfig, PageResp } from '@/types'

// 读取节点配置
export function getNodeConfig(id: number) {
  return http.get<{ config: NodeConfig; config_version: number }>(
    `/admin/nodes/${id}/config`
  )
}

// 更新（下发）节点配置
export function updateNodeConfig(id: number, config: NodeConfig, baseVersion: number) {
  return http.put<{
    config_version: number
    apply_status?: string
    restart_triggered?: boolean
    restart_changed?: string[]
    restart_error?: string
  }>(`/admin/nodes/${id}/config`, {
    config,
    base_version: baseVersion,
  })
}

// 校验配置
export function validateNodeConfig(id: number, config: NodeConfig) {
  return http.post<{ valid: boolean; errors?: string[] }>(
    `/admin/nodes/${id}/config/validate`,
    { config }
  )
}

// 强制 reload
export function reloadNodeConfig(id: number) {
  return http.post<{ message?: string }>(`/admin/nodes/${id}/config/reload`)
}

// 获取配置历史
export function getNodeConfigHistory(
  id: number,
  params: { page?: number; pageSize?: number }
) {
  return http.get<PageResp<ConfigHistory>>(
    `/admin/nodes/${id}/config/history`,
    params
  )
}

// 回滚配置
export function rollbackNodeConfig(id: number, version: number) {
  return http.post<{ config_version: number; apply_status: string; restart_error?: string }>(
    `/admin/nodes/${id}/config/rollback`,
    { version }
  )
}

export function getConfigDeploymentStatus(id: number, isPublic: boolean) {
  const group = isPublic ? 'public-nodes' : 'nodes'
  return http.get<ConfigDeploymentStatus>(`/admin/${group}/${id}/config/status`)
}
