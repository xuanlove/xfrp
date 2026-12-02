// 公开认证 API（无需登录，使用 /api/auth/* 前缀）
import { http } from './http'
import type { CaptchaResult, PublicSettings, RegisterPayload } from '@/types'

// 获取图形验证码
export function getCaptcha() {
  return http.get<CaptchaResult>('/api/auth/captcha')
}

// 获取公开系统设置（注册模式/验证码开关/2FA 开关）
export function getPublicSettings() {
  return http.get<PublicSettings>('/api/auth/settings')
}

// 用户注册
export function register(payload: RegisterPayload) {
  return http.post<{ id: number; username: string }>('/api/auth/register', payload)
}
