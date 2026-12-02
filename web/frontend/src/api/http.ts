// HTTP 客户端封装（基于原生 fetch）
//
// S5：登录态由后端下发的 httpOnly Cookie 携带（credentials: 'same-origin'），
// 前端不再持有/存储 JWT，XSS 无法窃取 token。
// 所有请求携带 X-Requested-With 头：Cookie 认证的写接口以此为 CSRF 校验依据
// （跨站表单/简单请求无法携带自定义头）。

import type { ApiResp } from '@/types'

// 构建查询字符串
export function buildQueryString(params: Record<string, any>): string {
  if (!params) return ''
  const parts: string[] = []
  Object.keys(params).forEach((key) => {
    const v = params[key]
    if (v === undefined || v === null || v === '') return
    parts.push(`${encodeURIComponent(key)}=${encodeURIComponent(String(v))}`)
  })
  return parts.length ? `?${parts.join('&')}` : ''
}

// 请求选项
export interface RequestOptions {
  method?: 'GET' | 'POST' | 'PUT' | 'DELETE'
  body?: any
  headers?: Record<string, string>
  // 是否以 FormData 方式发送（不做 JSON 序列化）
  formData?: boolean
}

export class HttpError extends Error {
  constructor(public readonly status: number, message: string) {
    super(message)
  }
}

// 核心请求方法
export async function request<T = any>(
  url: string,
  options: RequestOptions = {}
): Promise<T> {
  const { method = 'GET', body, headers = {}, formData = false } = options

  const finalHeaders: Record<string, string> = {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
    ...headers,
  }

  // 默认 json
  let reqBody: BodyInit | undefined
  if (body !== undefined && body !== null) {
    if (formData) {
      reqBody = body as BodyInit
    } else {
      finalHeaders['Content-Type'] = 'application/json'
      reqBody = JSON.stringify(body)
    }
  }

  let resp: Response
  try {
    resp = await fetch(url, {
      method,
      headers: finalHeaders,
      body: reqBody,
      cache: 'no-store',
      credentials: 'same-origin',
    })
  } catch (e) {
    throw new Error('网络请求失败，请检查网络连接')
  }

  // 401 处理：跳转登录页（登录态提示由 auth store 在 profile 拉取失败时清理）
  if (resp.status === 401) {
    // 避免在登录页时循环跳转
    if (!window.location.pathname.endsWith('/login')) {
      // 开发时 base 为 /，构建后 base 为 /admin/
      const loginPath = import.meta.env.DEV ? '/login' : '/admin/login'
      window.location.href = loginPath
    }
    throw new Error('登录已过期，请重新登录')
  }

  let data: ApiResp<T>
  try {
    data = (await resp.json()) as ApiResp<T>
  } catch (e) {
    throw new Error(`服务端响应解析失败（HTTP ${resp.status}）`)
  }

  if (data.code !== 0) {
    throw new HttpError(resp.status, data.msg || '请求失败')
  }
  return data.data
}

// 导出便捷方法
export const http = {
  get<T = any>(url: string, params?: Record<string, any>): Promise<T> {
    const qs = params ? buildQueryString(params) : ''
    return request<T>(`${url}${qs}`)
  },
  post<T = any>(url: string, body?: any): Promise<T> {
    return request<T>(url, { method: 'POST', body })
  },
  put<T = any>(url: string, body?: any): Promise<T> {
    return request<T>(url, { method: 'PUT', body })
  },
  delete<T = any>(url: string): Promise<T> {
    return request<T>(url, { method: 'DELETE' })
  },
}

export default http
