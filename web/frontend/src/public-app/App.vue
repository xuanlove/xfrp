<script setup lang="ts">
// 前台公开页根组件
import { useRoute } from 'vue-router'
import { computed, ref, watch } from 'vue'
import { useSiteSettings } from './siteSettings'
import { logout } from './api'
import { getUser, clearSession } from './auth'

const route = useRoute()
const year = computed(() => new Date().getFullYear())

const site = useSiteSettings()

// 登录态（登录/登出后导航触发重新读取）
const currentUser = ref(getUser())
const loggingOut = ref(false)
watch(
  () => route.fullPath,
  () => {
    currentUser.value = getUser()
  }
)

async function handleLogout() {
  if (loggingOut.value) return
  loggingOut.value = true
  try {
    await logout()
    clearSession()
    currentUser.value = null
    ElMessage.success('已退出登录')
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '退出登录失败，请重试')
  } finally {
    loggingOut.value = false
  }
}

const siteTitle = computed(() => site.value?.site_title || 'XFrp')
const siteCopyright = computed(() => site.value?.site_copyright || `© ${year.value} XFrp · 公共节点目录`)
const siteIcp = computed(() => site.value?.site_icp || '')
const siteUrl = computed(() => site.value?.site_url || '')

// 设置浏览器标题
watch(
  () => site.value?.site_title,
  (title) => {
    document.title = title || 'XFrp'
  },
  { immediate: true }
)

// 设置 favicon
watch(
  () => site.value?.site_favicon,
  (favicon) => {
    let link = document.querySelector<HTMLLinkElement>('link[rel="icon"]')
    if (!link) {
      link = document.createElement('link')
      link.rel = 'icon'
      document.head.appendChild(link)
    }
    link.href = favicon || '/favicon.ico'
  },
  { immediate: true }
)
</script>

<template>
  <div class="public-app">
    <!-- 顶部导航 -->
    <header class="public-header">
      <div class="public-header__inner">
        <router-link to="/" class="public-logo">
          <span class="public-logo__text">{{ siteTitle }}</span>
          <span class="public-logo__badge">公共节点目录</span>
        </router-link>
        <nav class="public-nav">
          <router-link to="/" class="public-nav__link">节点列表</router-link>
          <router-link to="/install" class="public-nav__link">安装</router-link>
          <template v-if="currentUser">
            <a href="/admin/public-nodes?mine=1" class="public-nav__link">我的提交</a>
            <span class="public-nav__user">
              {{ currentUser.nickname || currentUser.username }}
            </span>
            <a href="#" class="public-nav__link" @click.prevent="handleLogout">退出</a>
          </template>
          <router-link v-else to="/login" class="public-nav__link">登录</router-link>
        </nav>
      </div>
    </header>

    <!-- 主内容 -->
    <main class="public-main">
      <router-view />
    </main>

    <!-- 页脚 -->
    <footer class="public-footer">
      <div class="public-footer__inner">
        <span>{{ siteCopyright }}</span>
        <div class="public-footer__right">
          <a
            v-if="siteUrl"
            class="public-footer__link"
            :href="siteUrl"
            target="_blank"
            rel="noopener"
          >{{ siteUrl }}</a>
          <a
            v-if="siteIcp"
            class="public-footer__link"
            href="https://beian.miit.gov.cn/"
            target="_blank"
            rel="noopener"
          >{{ siteIcp }}</a>
          <span class="public-footer__hint">公共节点由社区维护，使用前请自行验证安全性</span>
        </div>
      </div>
    </footer>
  </div>
</template>

<style scoped lang="scss">
.public-app {
  min-height: 100vh;
  display: flex;
  flex-direction: column;
  background-color: #f5f7fa;
}

.public-header {
  background: #fff;
  border-bottom: 1px solid #e4e7ed;
  box-shadow: 0 1px 4px rgba(0, 21, 41, 0.06);
  position: sticky;
  top: 0;
  z-index: 100;

  &__inner {
    max-width: 1200px;
    margin: 0 auto;
    padding: 0 24px;
    height: 64px;
    display: flex;
    align-items: center;
    justify-content: space-between;
  }
}

.public-logo {
  display: flex;
  align-items: center;
  gap: 10px;
  text-decoration: none;

  &__text {
    font-size: 22px;
    font-weight: 700;
    color: #303133;
    letter-spacing: -0.5px;
  }

  &__badge {
    font-size: 12px;
    color: #909399;
    background: #f0f2f5;
    padding: 2px 8px;
    border-radius: 4px;
  }
}

.public-nav {
  display: flex;
  align-items: center;
  gap: 8px;

  &__link {
    text-decoration: none;
    color: #606266;
    font-size: 14px;
    padding: 8px 16px;
    border-radius: 6px;
    transition: all 0.2s;

    &:hover {
      color: #409eff;
      background: #ecf5ff;
    }

    &.router-link-exact-active {
      color: #409eff;
      font-weight: 600;
    }
  }

  &__user {
    font-size: 14px;
    color: #303133;
    font-weight: 500;
    padding: 0 4px;
    max-width: 120px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.public-main {
  flex: 1;
  max-width: 1200px;
  width: 100%;
  margin: 0 auto;
  padding: 24px;
  box-sizing: border-box;
}

.public-footer {
  background: #fff;
  border-top: 1px solid #e4e7ed;
  padding: 16px 0;

  &__inner {
    max-width: 1200px;
    margin: 0 auto;
    padding: 0 24px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 13px;
    color: #909399;
  }

  &__hint {
    font-size: 12px;
  }

  &__right {
    display: flex;
    align-items: center;
    gap: 16px;
  }

  &__link {
    color: #909399;
    text-decoration: none;
    transition: color 0.2s;

    &:hover {
      color: #409eff;
    }
  }
}

@media (max-width: 768px) {
  .public-header__inner,
  .public-main,
  .public-footer__inner {
    padding: 0 16px;
  }

  .public-nav {
    gap: 4px;

    &__link {
      padding: 6px 10px;
      font-size: 13px;
    }
  }

  .public-logo__badge {
    display: none;
  }

  .public-footer__inner {
    flex-direction: column;
    gap: 4px;
    text-align: center;
  }
}
</style>
