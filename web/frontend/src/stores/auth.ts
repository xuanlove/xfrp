// 认证 Pinia store
//
// S5：登录态由后端 httpOnly Cookie 携带，前端不存储 JWT。
// localStorage 仅保留非敏感的过期时间提示（xfrp_expires_at），
// 用于页面刷新后恢复"已登录"初始视图；真实有效性以 Cookie +
// fetchProfile() 结果为准。
import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import * as authApi from '@/api/auth'
import type { LoginResult, User, UserRole } from '@/types'

const EXPIRES_KEY = 'xfrp_expires_at'

// 角色权限等级（数字越大权限越高）
const ROLE_LEVEL: Record<UserRole, number> = {
  viewer: 1,
  operator: 2,
  admin: 3,
  superadmin: 4,
}

export const useAuthStore = defineStore('auth', () => {
  // 当前用户
  const user = ref<User | null>(null)
  // 过期时间戳（毫秒）——非敏感提示，真实登录态在 httpOnly Cookie 中
  const expiresAt = ref<number>(
    Number(localStorage.getItem(EXPIRES_KEY)) || 0
  )

  // 是否已登录（依据过期时间提示；Cookie 失效时首次 API 调用会 401 纠正）
  const isLoggedIn = computed(() => expiresAt.value > Date.now())

  // 当前用户角色
  const role = computed<UserRole | null>(() => user.value?.role ?? null)

  // 角色快捷判断
  const isSuperAdmin = computed(() => role.value === 'superadmin')
  const isAdmin = computed(() => role.value === 'admin')
  const isOperator = computed(() => role.value === 'operator')
  const isViewer = computed(() => role.value === 'viewer')

  // 当前用户权限等级
  const roleLevel = computed(() =>
    role.value ? ROLE_LEVEL[role.value] : 0
  )

  /**
   * 通用角色校验：判断当前用户角色是否在允许列表内
   * @param roles 允许访问的角色列表，为空或 undefined 表示不限制
   */
  function hasRole(roles?: UserRole[]): boolean {
    if (!roles || roles.length === 0) return true
    if (!role.value) return false
    return roles.includes(role.value)
  }

  /**
   * 权限等级判断：当前用户权限等级是否 >= 指定角色的等级
   */
  function hasLevelAtLeast(minRole: UserRole): boolean {
    return roleLevel.value >= ROLE_LEVEL[minRole]
  }

  // ---- 业务权限辅助方法 ----

  // 用户管理（superadmin / admin）
  const canManageUsers = computed(() =>
    hasRole(['superadmin', 'admin'])
  )

  // 审计日志查看（superadmin / admin）
  const canViewAuditLogs = computed(() =>
    hasRole(['superadmin', 'admin'])
  )

  // 节点管理写入（superadmin / admin / operator）
  const canManageNodes = computed(() =>
    hasRole(['superadmin', 'admin', 'operator'])
  )

  // 公共节点全局管理（superadmin / admin）：查看/管理所有公共节点、手动新建、审核
  const canManageAllPublicNodes = computed(() =>
    hasRole(['superadmin', 'admin'])
  )

  // 社区审核（superadmin / admin）
  const canAuditPublicNodes = computed(() =>
    hasRole(['superadmin', 'admin'])
  )

  /**
   * 判断当前用户是否有权管理某个公共节点
   * 管理员可管理所有节点；非管理员（operator/viewer）仅能管理自己提交的节点
   * @param submitterId 节点的提交者用户 ID（管理员手动添加的平台节点为 null）
   */
  function canManagePublicNode(submitterId?: number | null): boolean {
    if (hasRole(['superadmin', 'admin'])) return true
    if (submitterId == null) return false
    return user.value?.id === submitterId
  }

  // 邀请码管理（superadmin / admin）
  const canManageInviteCodes = computed(() =>
    hasRole(['superadmin', 'admin'])
  )

  // 系统设置管理（仅 superadmin）
  const canManageSettings = computed(() => role.value === 'superadmin')

  // 是否已启用 2FA
  const totpEnabled = computed(() => (user.value?.totp_enabled ?? 0) === 1)

  // 是否需要强制修改密码
  const needChangePassword = computed(
    () => user.value?.must_change_password === true
  )

  // 更新登录态提示（登录成功时调用；JWT 本身由后端写入 httpOnly Cookie）
  function updateSession(expiresIn: number) {
    const expires = Date.now() + expiresIn * 1000
    expiresAt.value = expires
    localStorage.setItem(EXPIRES_KEY, String(expires))
  }

  // 登录（第一步：账号密码 + 可选验证码）
  // 若返回 requires_totp=true，调用方需进一步调用 loginTotp
  async function login(
    username: string,
    password: string,
    captchaKey?: string,
    captchaCode?: string
  ): Promise<
    | { totpRequired: true; totpToken: string; expiresIn: number }
    | { totpRequired: false; result: LoginResult }
  > {
    const resp = await authApi.login(username, password, captchaKey, captchaCode)
    if ('requires_totp' in resp && resp.requires_totp === true) {
      // 2FA 二次校验：返回预认证令牌（仅存内存，用于第二步）
      return {
        totpRequired: true,
        totpToken: resp.totp_token,
        expiresIn: resp.expires_in,
      }
    }
    // 直接登录成功（此处 resp 已收窄为 LoginResult）
    const result = resp as LoginResult
    updateSession(result.expires_in)
    user.value = result.user
    return { totpRequired: false, result }
  }

  // 2FA 登录第二步
  async function loginTotp(totpToken: string, totpCode: string) {
    const result = await authApi.loginTotp(totpToken, totpCode)
    updateSession(result.expires_in)
    user.value = result.user
    return result
  }

  // 退出登录
  async function logout() {
    try {
      await authApi.logout()
    } catch (e) {
      // 即使后端调用失败也继续清理本地状态
      // （登出接口清除 Cookie 失败时，Cookie 随 JWT 过期自动失效）
    }
    user.value = null
    expiresAt.value = 0
    localStorage.removeItem(EXPIRES_KEY)
  }

  // 拉取当前用户信息
  async function fetchProfile() {
    const u = await authApi.getProfile()
    user.value = u
    return u
  }

  // 清除强制改密标志（修改密码成功后调用）
  function clearMustChangePassword() {
    if (user.value) {
      user.value = { ...user.value, must_change_password: false }
    }
  }

  return {
    // state
    user,
    expiresAt,
    // getters
    isLoggedIn,
    role,
    roleLevel,
    isSuperAdmin,
    isAdmin,
    isOperator,
    isViewer,
    canManageUsers,
    canViewAuditLogs,
    canManageNodes,
    canManageAllPublicNodes,
    canManagePublicNode,
    canAuditPublicNodes,
    canManageInviteCodes,
    canManageSettings,
    totpEnabled,
    needChangePassword,
    // actions
    login,
    loginTotp,
    logout,
    fetchProfile,
    updateSession,
    hasRole,
    hasLevelAtLeast,
    clearMustChangePassword,
  }
})
