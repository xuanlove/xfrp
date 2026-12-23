<script setup lang="ts">
// 后台主布局
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  Menu as IconMenu,
  Monitor,
  Odometer,
  List,
  Share,
  SetUp,
  User,
  Document,
  ArrowDown,
  Fold,
  Expand,
  Ticket,
  Setting,
  Key,
} from '@element-plus/icons-vue'
import { useAuthStore } from '@/stores/auth'
import { listPublicNodes } from '@/api/publicNode'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()

// 侧边栏折叠状态
const isCollapse = ref(false)
// 是否移动端
const isMobile = ref(window.innerWidth < 768)

// 待审核数量
const pendingCount = ref(0)

// 当前激活菜单
const activeMenu = computed(() => route.path)

// 角色标签颜色
const roleTagType = computed(() => {
  switch (auth.role) {
    case 'superadmin':
      return 'danger'
    case 'admin':
      return 'warning'
    case 'operator':
      return 'primary'
    case 'viewer':
      return 'info'
    default:
      return 'info'
  }
})

// 处理窗口大小变化
function handleResize() {
  isMobile.value = window.innerWidth < 768
  if (isMobile.value) {
    isCollapse.value = true
  }
}

// 退出登录
async function handleLogout() {
  try {
    await ElMessageBox.confirm('确定要退出登录吗？', '提示', {
      type: 'warning',
    })
  } catch {
    return
  }
  await auth.logout()
  router.push('/login')
}

// 个人资料
function handleProfile() {
  router.push('/two-factor')
}

// 修改密码
const passwordDialogVisible = ref(false)
const passwordForm = ref({
  old_password: '',
  new_password: '',
  confirm_password: '',
})
const passwordSubmitting = ref(false)

async function handleChangePassword() {
  if (!passwordForm.value.old_password || !passwordForm.value.new_password) {
    ElMessage.warning('请填写完整')
    return
  }
  if (passwordForm.value.new_password !== passwordForm.value.confirm_password) {
    ElMessage.warning('两次输入的新密码不一致')
    return
  }
  passwordSubmitting.value = true
  try {
    const { changePassword } = await import('@/api/auth')
    await changePassword(
      passwordForm.value.old_password,
      passwordForm.value.new_password
    )
    ElMessage.success('密码修改成功')
    passwordDialogVisible.value = false
    passwordForm.value = {
      old_password: '',
      new_password: '',
      confirm_password: '',
    }
  } catch (e: any) {
    ElMessage.error(e.message || '密码修改失败')
  } finally {
    passwordSubmitting.value = false
  }
}

// 拉取待审核数量（只取 total，不拉全量数据）
async function fetchPendingCount() {
  if (!auth.isLoggedIn || !auth.canAuditPublicNodes) return
  try {
    const resp = await listPublicNodes({ page: 1, pageSize: 1, audit_status: 'pending' })
    pendingCount.value = resp.total || 0
  } catch {
    // 忽略错误
  }
}

// 切换侧边栏
function toggleSidebar() {
  isCollapse.value = !isCollapse.value
}

onMounted(() => {
  window.addEventListener('resize', handleResize)
  handleResize()
  // 拉取当前用户信息
  if (auth.isLoggedIn && !auth.user) {
    auth.fetchProfile().catch(() => {})
  }
  fetchPendingCount()
})
</script>

<template>
  <el-container class="admin-layout">
    <!-- 侧边栏 -->
    <el-aside
      :width="isCollapse ? '64px' : '220px'"
      class="admin-aside"
    >
      <div class="admin-logo">
        <span v-if="!isCollapse">XFrp 管理后台</span>
        <span v-else>XF</span>
      </div>
      <el-menu
        :default-active="activeMenu"
        :collapse="isCollapse"
        :collapse-transition="false"
        router
        background-color="#304156"
        text-color="#bfcbd9"
        active-text-color="#409eff"
      >
        <el-menu-item index="/dashboard">
          <el-icon><Monitor /></el-icon>
          <template #title>仪表盘</template>
        </el-menu-item>
        <el-menu-item v-if="auth.canManageNodes" index="/operations">
          <el-icon><Odometer /></el-icon>
          <template #title>运行状态</template>
        </el-menu-item>
        <el-menu-item v-if="auth.canManageNodes" index="/jobs">
          <el-icon><List /></el-icon>
          <template #title>任务中心</template>
        </el-menu-item>
        <el-menu-item index="/nodes">
          <el-icon><IconMenu /></el-icon>
          <template #title>节点管理</template>
        </el-menu-item>
        <el-menu-item v-if="auth.isAdmin || auth.isSuperAdmin" index="/rollouts">
          <el-icon><SetUp /></el-icon>
          <template #title>分批变更</template>
        </el-menu-item>
        <el-menu-item index="/public-nodes">
          <el-icon><Share /></el-icon>
          <template #title>公共节点</template>
        </el-menu-item>
        <el-menu-item v-if="auth.canAuditPublicNodes" index="/public-nodes/audit">
          <el-icon><Document /></el-icon>
          <template #title>
            <span class="menu-title">社区审核</span>
            <span
              v-if="pendingCount > 0"
              class="pending-count"
            >{{ pendingCount > 99 ? '99+' : pendingCount }}</span>
          </template>
        </el-menu-item>
        <el-menu-item v-if="auth.canManageUsers" index="/users">
          <el-icon><User /></el-icon>
          <template #title>用户管理</template>
        </el-menu-item>
        <el-menu-item v-if="auth.canManageInviteCodes" index="/invite-codes">
          <el-icon><Ticket /></el-icon>
          <template #title>邀请码管理</template>
        </el-menu-item>
        <el-menu-item index="/two-factor">
          <el-icon><Key /></el-icon>
          <template #title>两步验证</template>
        </el-menu-item>
        <el-menu-item v-if="auth.isAdmin || auth.isSuperAdmin" index="/notifications">
          <el-icon><Document /></el-icon>
          <template #title>通知投递</template>
        </el-menu-item>
        <el-menu-item v-if="auth.canManageSettings" index="/settings">
          <el-icon><Setting /></el-icon>
          <template #title>系统设置</template>
        </el-menu-item>
        <el-menu-item v-if="auth.canViewAuditLogs" index="/audit-logs">
          <el-icon><Document /></el-icon>
          <template #title>审计日志</template>
        </el-menu-item>
      </el-menu>
    </el-aside>

    <el-container>
      <!-- 顶栏 -->
      <el-header class="admin-header">
        <div class="admin-header__left">
          <el-icon class="toggle-btn" @click="toggleSidebar">
            <Fold v-if="!isCollapse" />
            <Expand v-else />
          </el-icon>
        </div>
        <div class="admin-header__right">
          <el-tag
            v-if="auth.user?.role_text"
            :type="roleTagType"
            size="small"
            effect="plain"
            class="role-tag"
          >
            {{ auth.user.role_text }}
          </el-tag>
          <el-dropdown @command="(cmd: string) => {
            if (cmd === 'profile') handleProfile()
            else if (cmd === 'password') passwordDialogVisible = true
            else if (cmd === 'logout') handleLogout()
          }">
            <span class="user-info">
              {{ auth.user?.nickname || auth.user?.username || '管理员' }}
              <el-icon><ArrowDown /></el-icon>
            </span>
            <template #dropdown>
              <el-dropdown-menu>
                <el-dropdown-item command="profile">两步验证</el-dropdown-item>
                <el-dropdown-item command="password">修改密码</el-dropdown-item>
                <el-dropdown-item command="logout" divided>退出登录</el-dropdown-item>
              </el-dropdown-menu>
            </template>
          </el-dropdown>
        </div>
      </el-header>

      <!-- 主内容区 -->
      <el-main class="admin-main">
        <router-view v-slot="{ Component }">
          <transition name="fade-transform" mode="out-in">
            <component :is="Component" />
          </transition>
        </router-view>
      </el-main>
    </el-container>

    <!-- 修改密码对话框 -->
    <el-dialog
      v-model="passwordDialogVisible"
      title="修改密码"
      width="420px"
    >
      <el-form
        :model="passwordForm"
        label-width="100px"
        @submit.prevent="handleChangePassword"
      >
        <el-form-item label="原密码">
          <el-input
            v-model="passwordForm.old_password"
            type="password"
            show-password
            placeholder="请输入原密码"
          />
        </el-form-item>
        <el-form-item label="新密码">
          <el-input
            v-model="passwordForm.new_password"
            type="password"
            show-password
            placeholder="请输入新密码"
          />
        </el-form-item>
        <el-form-item label="确认新密码">
          <el-input
            v-model="passwordForm.confirm_password"
            type="password"
            show-password
            placeholder="请再次输入新密码"
          />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="passwordDialogVisible = false">取消</el-button>
        <el-button
          type="primary"
          :loading="passwordSubmitting"
          @click="handleChangePassword"
        >
          确定
        </el-button>
      </template>
    </el-dialog>
  </el-container>
</template>

<style scoped lang="scss">
.admin-layout {
  height: 100vh;
}

.admin-aside {
  background-color: #304156;
  transition: width 0.28s;
  overflow: hidden;
}

.admin-logo {
  height: 60px;
  line-height: 60px;
  text-align: center;
  color: #fff;
  font-size: 18px;
  font-weight: 600;
  background-color: #2b3a4d;
  overflow: hidden;
  white-space: nowrap;
}

.admin-header {
  background-color: #fff;
  border-bottom: 1px solid #e6e6e6;
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 16px;
  box-shadow: 0 1px 4px rgba(0, 21, 41, 0.08);

  &__left {
    display: flex;
    align-items: center;
  }

  &__right {
    display: flex;
    align-items: center;
    gap: 12px;
  }
}

.role-tag {
  margin-right: 4px;
}

.toggle-btn {
  font-size: 20px;
  cursor: pointer;
  color: #5a5e66;

  &:hover {
    color: #409eff;
  }
}

.user-info {
  display: flex;
  align-items: center;
  cursor: pointer;
  gap: 4px;
  color: #5a5e66;

  &:hover {
    color: #409eff;
  }
}

.admin-main {
  background-color: #f0f2f5;
  padding: 16px;
  overflow-y: auto;
}

.menu-title {
  display: inline-block;
}

.pending-count {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 18px;
  height: 18px;
  padding: 0 5px;
  margin-left: 8px;
  font-size: 11px;
  font-weight: 600;
  line-height: 1;
  color: #fff;
  background-color: #f56c6c;
  border-radius: 9px;
}

:deep(.el-menu) {
  border-right: none;
}
</style>
