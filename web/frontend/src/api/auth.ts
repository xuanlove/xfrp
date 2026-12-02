// 认证相关 API
import { http } from './http'
import type {
  LoginResp,
  LoginResult,
  TotpConfirmResult,
  TotpSetupResult,
  User,
} from '@/types'

// 登录（第一步：账号密码 + 可选验证码）
// 返回 LoginResp：若 requires_totp=true 则需进入第二步；否则直接返回 token
export function login(
  username: string,
  password: string,
  captchaKey?: string,
  captchaCode?: string
) {
  return http.post<LoginResp>('/admin/auth/login', {
    username,
    password,
    captcha_key: captchaKey,
    captcha_code: captchaCode,
  })
}

// 2FA 登录第二步：提交预认证令牌与 TOTP 验证码
export function loginTotp(totpToken: string, totpCode: string) {
  return http.post<LoginResult>('/admin/auth/login/totp', {
    totp_token: totpToken,
    totp_code: totpCode,
  })
}

// 退出登录
export function logout() {
  return http.post<void>('/admin/auth/logout')
}

// 获取当前用户信息
export function getProfile() {
  return http.get<User>('/admin/auth/profile')
}

// 修改密码
export function changePassword(oldPassword: string, newPassword: string) {
  return http.put<void>('/admin/auth/password', {
    old_password: oldPassword,
    new_password: newPassword,
  })
}

// 2FA 绑定：生成密钥与 otpauth URI（密钥未持久化）
export function totpSetup() {
  return http.get<TotpSetupResult>('/admin/auth/totp/setup')
}

// 2FA 绑定确认：校验首次验证码后持久化密钥，返回一次性恢复码（仅此一次）
export function totpConfirm(totpCode: string) {
  return http.post<TotpConfirmResult>('/admin/auth/totp/confirm', {
    totp_code: totpCode,
  })
}

// 2FA 解绑：需验证当前 TOTP 验证码或登录密码
export function totpDisable(payload: { totp_code?: string; password?: string }) {
  return http.post<void>('/admin/auth/totp/disable', payload)
}
