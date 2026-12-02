// 系统设置管理 API
import { http, request } from './http'
import type { AiTestResult, SettingItem, SettingUpdatePayload, SettingValues } from '@/types'

// 获取全部系统设置（含描述）
export function listSettings() {
  return http.get<SettingItem[]>('/admin/settings')
}

// 获取系统设置值（key-value 平铺）
export function getSettingValues() {
  return http.get<SettingItem[]>('/admin/settings').then((items) => {
    const result: Record<string, string> = {}
    items.forEach((item) => {
      result[item.key] = item.value
    })
    return result as unknown as SettingValues
  })
}

// 批量更新系统设置
export function updateSettings(payload: SettingUpdatePayload) {
  return http.put<SettingValues>('/admin/settings', payload)
}

// 上传网站 favicon（multipart/form-data）
export function uploadFavicon(file: File) {
  const formData = new FormData()
  formData.append('file', file)
  return request<{ url: string }>('/admin/settings/favicon', {
    method: 'POST',
    body: formData,
    formData: true,
  })
}

// 移除网站 favicon（恢复默认）
export function removeFavicon() {
  return http.delete<void>('/admin/settings/favicon')
}

// 测试 AI 接口连接（使用前端提交的临时配置，未填写字段回退到已保存配置）
export function testAiConnection(payload: {
  ai_provider: string
  ai_base_url: string
  ai_api_key: string
  ai_model: string
}) {
  return http.post<AiTestResult>('/admin/settings/ai-test', payload)
}
