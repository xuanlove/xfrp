// 前台公开页登录态管理
// 复用后台登录 JWT：登录态由后端 httpOnly Cookie 携带（S5），
// 前端 localStorage 仅保留非敏感的用户信息与过期时间提示，
// 实现前后台登录态互通（同一 Cookie 作用于 / 与 /admin）。

const EXPIRES_KEY = 'xfrp_expires_at'
const USER_KEY = 'xfrp_user'

// 登录用户信息（对应后台 userProfile 精简字段）
export interface PublicUser {
  id: number
  username: string
  email: string
  nickname: string
  role: string
  role_text: string
}

// 记录登录态提示（非敏感：仅过期时间，JWT 在 httpOnly Cookie 中）
export function setSessionHint(expiresIn: number): void {
  localStorage.setItem(EXPIRES_KEY, String(Date.now() + expiresIn * 1000))
}

// 清除登录态（登出 / 失效时调用）
export function clearSession(): void {
  localStorage.removeItem(EXPIRES_KEY)
  localStorage.removeItem(USER_KEY)
}

export function getUser(): PublicUser | null {
  const raw = localStorage.getItem(USER_KEY)
  if (!raw) return null
  try {
    return JSON.parse(raw) as PublicUser
  } catch {
    return null
  }
}

export function setUser(user: PublicUser): void {
  localStorage.setItem(USER_KEY, JSON.stringify(user))
}

// 是否已登录（依据过期时间提示；Cookie 真实失效时接口 401 纠正）
export function isLoggedIn(): boolean {
  const expires = Number(localStorage.getItem(EXPIRES_KEY)) || 0
  return expires > Date.now()
}
