// 路由配置
import { createRouter, createWebHistory } from 'vue-router'
import type { RouteRecordRaw } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import type { UserRole } from '@/types'

// 开发时 base 为 /，构建后部署在 /admin/ 下
const routerBase = import.meta.env.DEV ? '/' : '/admin/'

// 角色 - 路由 meta.roles 扩展类型
declare module 'vue-router' {
  interface RouteMeta {
    title?: string
    requiresAuth?: boolean
    /** 允许访问的角色列表，未设置或为空数组表示所有已登录用户可访问 */
    roles?: UserRole[]
  }
}

const router = createRouter({
  history: createWebHistory(routerBase),
  routes: [
    {
      path: '/login',
      name: 'Login',
      component: () => import('@/views/Login.vue'),
      meta: { requiresAuth: false, title: '登录' },
    },
    {
      path: '/register',
      name: 'Register',
      component: () => import('@/views/Register.vue'),
      meta: { requiresAuth: false, title: '注册' },
    },
    {
      path: '/change-password',
      name: 'ChangePassword',
      component: () => import('@/views/ChangePassword.vue'),
      meta: { requiresAuth: true, title: '修改密码' },
    },
    {
      path: '/',
      component: () => import('@/layouts/AdminLayout.vue'),
      meta: { requiresAuth: true },
      children: [
        {
          path: '',
          redirect: '/dashboard',
        },
        {
          path: 'dashboard',
          name: 'Dashboard',
          component: () => import('@/views/Dashboard.vue'),
          meta: { title: '仪表盘' },
        },
        {
          path: 'operations',
          name: 'Operations',
          component: () => import('@/views/system/Operations.vue'),
          meta: { title: '运行状态', roles: ['superadmin', 'admin', 'operator'] },
        },
        {
          path: 'jobs',
          name: 'Jobs',
          component: () => import('@/views/system/Jobs.vue'),
          meta: { title: '任务中心', roles: ['superadmin', 'admin', 'operator'] },
        },
        {
          path: 'rollouts',
          name: 'Rollouts',
          component: () => import('@/views/node/Rollouts.vue'),
          meta: { title: '分批变更', roles: ['superadmin', 'admin'] },
        },
        {
          path: 'nodes',
          name: 'NodeList',
          component: () => import('@/views/node/NodeList.vue'),
          meta: { title: '节点管理' },
        },
        {
          path: 'nodes/create',
          name: 'NodeCreate',
          component: () => import('@/views/node/NodeEdit.vue'),
          meta: {
            title: '新建节点',
            roles: ['superadmin', 'admin', 'operator'],
          },
        },
        {
          path: 'nodes/:id/edit',
          name: 'NodeEdit',
          component: () => import('@/views/node/NodeEdit.vue'),
          meta: {
            title: '编辑节点',
            roles: ['superadmin', 'admin', 'operator'],
          },
        },
        {
          path: 'nodes/:id/config',
          name: 'NodeConfigEdit',
          component: () => import('@/views/node/NodeConfigEdit.vue'),
          meta: {
            title: '节点配置',
            roles: ['superadmin', 'admin', 'operator'],
          },
        },
        {
          path: 'nodes/:id',
          name: 'NodeDetail',
          component: () => import('@/views/node/NodeDetail.vue'),
          meta: { title: '节点详情' },
        },
        {
          path: 'notifications',
          name: 'Notifications',
          component: () => import('@/views/system/Notifications.vue'),
          meta: { title: '通知投递', roles: ['superadmin', 'admin'] },
        },
        {
          path: 'public-nodes',
          name: 'PublicNodeList',
          component: () => import('@/views/public-node/PublicNodeList.vue'),
          meta: { title: '公共节点' },
        },
        {
          path: 'public-nodes/audit',
          name: 'PublicNodeAudit',
          component: () => import('@/views/public-node/PublicNodeAudit.vue'),
          meta: {
            title: '社区审核',
            roles: ['superadmin', 'admin'],
          },
        },
        {
          path: 'public-nodes/create',
          name: 'PublicNodeCreate',
          component: () => import('@/views/public-node/PublicNodeEdit.vue'),
          meta: {
            title: '新建公共节点',
          },
        },
        {
          path: 'public-nodes/:id',
          name: 'PublicNodeDetail',
          component: () => import('@/views/public-node/PublicNodeDetail.vue'),
          meta: {
            title: '公共节点详情',
          },
        },
        {
          path: 'public-nodes/:id/edit',
          name: 'PublicNodeEdit',
          component: () => import('@/views/public-node/PublicNodeEdit.vue'),
          meta: {
            title: '编辑公共节点', roles: ['superadmin', 'admin'],
          },
        },
        {
          path: 'public-nodes/:id/config',
          name: 'PublicNodeConfigEdit',
          component: () => import('@/views/public-node/PublicNodeConfigEdit.vue'),
          meta: {
            title: '公共节点配置',
          },
        },
        {
          path: 'users',
          name: 'UserList',
          component: () => import('@/views/user/UserList.vue'),
          meta: {
            title: '用户管理',
            roles: ['superadmin', 'admin'],
          },
        },
        {
          path: 'invite-codes',
          name: 'InviteCodeList',
          component: () => import('@/views/invite/InviteCodeList.vue'),
          meta: {
            title: '邀请码管理',
            roles: ['superadmin', 'admin'],
          },
        },
        {
          path: 'two-factor',
          name: 'TwoFactorSetup',
          component: () => import('@/views/TwoFactorSetup.vue'),
          meta: { title: '两步验证' },
        },
        {
          path: 'settings',
          name: 'SystemSetting',
          component: () => import('@/views/system/SystemSetting.vue'),
          meta: {
            title: '系统设置',
            roles: ['superadmin'],
          },
        },
        {
          path: 'audit-logs',
          name: 'AuditLogList',
          component: () => import('@/views/audit/AuditLogList.vue'),
          meta: {
            title: '审计日志',
            roles: ['superadmin', 'admin'],
          },
        },
      ],
    },
    // 兜底：未匹配路由跳转首页
    {
      path: '/:pathMatch(.*)*',
      redirect: '/dashboard',
    },
  ] as RouteRecordRaw[],
})

// 全局前置守卫：未登录跳转 /login，无权限跳转 /dashboard
router.beforeEach(async (to, _from, next) => {
  const auth = useAuthStore()
  // 设置页面标题
  if (to.meta.title) {
    document.title = `${to.meta.title} - XFrp 管理后台`
  }
  if (to.meta.requiresAuth === false) {
    // 已登录用户访问登录页则跳转首页
    if (to.path === '/login' && auth.isLoggedIn) {
      next('/dashboard')
    } else {
      next()
    }
    return
  }
  if (!auth.isLoggedIn) {
    next({ path: '/login', query: { redirect: to.fullPath } })
    return
  }

  // 已登录但未拉取用户信息时，先拉取 profile 再校验角色
  if (!auth.user) {
    try {
      await auth.fetchProfile()
    } catch {
      // 拉 profile 失败（token 失效等），跳转登录
      await auth.logout()
      next({ path: '/login', query: { redirect: to.fullPath } })
      return
    }
  }

  // 强制改密：必须先修改密码才能访问其他页面
  if (auth.needChangePassword && to.path !== '/change-password') {
    next('/change-password')
    return
  }

  // 角色校验
  const allowedRoles = to.meta.roles
  if (allowedRoles && allowedRoles.length > 0) {
    if (!auth.role || !allowedRoles.includes(auth.role)) {
      // 无权限，提示并跳转仪表盘
      ElMessage.error('无权限访问该页面')
      next('/dashboard')
      return
    }
  }

  next()
})

export default router
