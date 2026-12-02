// 前台公开页路由
import { createRouter, createWebHistory } from 'vue-router'

// 前台部署在根路径 /，base 为 /
const router = createRouter({
  history: createWebHistory('/'),
  routes: [
    {
      path: '/',
      name: 'Home',
      component: () => import('./views/HomeView.vue'),
      meta: { title: '公共节点目录' },
    },
    {
      path: '/nodes/:id',
      name: 'NodeDetail',
      component: () => import('./views/NodeDetailView.vue'),
      meta: { title: '节点详情' },
    },
    {
      path: '/login',
      name: 'Login',
      component: () => import('./views/LoginView.vue'),
      meta: { title: '登录' },
    },
    {
      path: '/register',
      name: 'Register',
      component: () => import('./views/RegisterView.vue'),
      meta: { title: '注册' },
    },
    {
      path: '/install',
      name: 'Install',
      component: () => import('./views/InstallView.vue'),
      meta: { title: '安装' },
    },
    // 兜底
    {
      path: '/:pathMatch(.*)*',
      redirect: '/',
    },
  ],
})

router.beforeEach((to, _from, next) => {
  if (to.meta.title) {
    document.title = `${to.meta.title} - XFrp`
  }
  next()
})

export default router
