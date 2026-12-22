<script setup lang="ts">
// 用户管理
import { onMounted, reactive, ref } from 'vue'
import { Plus, Refresh, Search } from '@element-plus/icons-vue'
import {
  listUsers,
  createUser,
  updateUser,
  disableUser,
  type UserListQuery,
  type UserPayload,
} from '@/api/user'
import { useAuthStore } from '@/stores/auth'
import { formatDateTime } from '@/utils/format'
import type { User, UserRole, UserStatus } from '@/types'

const auth = useAuthStore()

const list = ref<User[]>([])
const total = ref(0)
const loading = ref(false)

const query = reactive<UserListQuery>({
  page: 1,
  pageSize: 20,
  keyword: '',
  role: undefined,
  status: undefined,
})

const roleOptions: { label: string; value: UserRole }[] = [
  { label: '超级管理员', value: 'superadmin' },
  { label: '管理员', value: 'admin' },
  { label: '操作员', value: 'operator' },
  { label: '只读', value: 'viewer' },
]

const statusOptions: { label: string; value: UserStatus }[] = [
  { label: '启用', value: 1 },
  { label: '禁用', value: 0 },
]

// 角色映射
const roleMap: Record<UserRole, { type: 'danger' | 'warning' | 'info' | 'primary'; label: string }> = {
  superadmin: { type: 'danger', label: '超级管理员' },
  admin: { type: 'warning', label: '管理员' },
  operator: { type: 'primary', label: '操作员' },
  viewer: { type: 'info', label: '只读' },
}

// 状态映射
const statusMap: Record<number, { type: 'success' | 'danger'; label: string }> = {
  1: { type: 'success', label: '启用' },
  0: { type: 'danger', label: '禁用' },
}

// 对话框
const dialogVisible = ref(false)
const dialogTitle = ref('新建用户')
const editingId = ref<number | null>(null)
const submitting = ref(false)
const formRef = ref()

const form = reactive<Required<UserPayload>>({
  username: '',
  password: '',
  email: '',
  nickname: '',
  role: 'viewer',
  status: 1,
})

const rules = {
  username: [{ required: true, message: '请输入用户名', trigger: 'blur' }],
  password: [
    {
      validator: (_r: any, value: string, cb: (e?: Error) => void) => {
        // 编辑模式下不强制要求密码
        if (!editingId.value && !value) {
          cb(new Error('请输入密码'))
        } else {
          cb()
        }
      },
      trigger: 'blur',
    },
  ],
  role: [{ required: true, message: '请选择角色', trigger: 'change' }],
  status: [{ required: true, message: '请选择状态', trigger: 'change' }],
}

async function loadList() {
  loading.value = true
  try {
    const params: UserListQuery = { page: query.page, pageSize: query.pageSize }
    if (query.keyword) params.keyword = query.keyword
    if (query.role) params.role = query.role
    if (query.status === 0 || query.status === 1) params.status = query.status
    const resp = await listUsers(params)
    list.value = resp.items || []
    total.value = resp.total || 0
  } catch (e: any) {
    ElMessage.error(e.message || '加载用户列表失败')
  } finally {
    loading.value = false
  }
}

function handleSearch() {
  query.page = 1
  loadList()
}

function handleReset() {
  query.keyword = ''
  query.role = undefined
  query.status = undefined
  query.page = 1
  loadList()
}

function handlePageChange(p: number) {
  query.page = p
  loadList()
}

function handleSizeChange(s: number) {
  query.pageSize = s
  query.page = 1
  loadList()
}

// 打开新建对话框
function handleCreate() {
  editingId.value = null
  dialogTitle.value = '新建用户'
  form.username = ''
  form.password = ''
  form.email = ''
  form.nickname = ''
  form.role = 'viewer'
  form.status = 1
  dialogVisible.value = true
}

// 打开编辑对话框
function handleEdit(row: User) {
  editingId.value = row.id
  dialogTitle.value = '编辑用户'
  form.username = row.username
  form.password = ''
  form.email = row.email
  form.nickname = row.nickname
  form.role = row.role
  form.status = row.status
  dialogVisible.value = true
}

// 提交
async function handleSubmit() {
  if (!formRef.value) return
  try {
    await formRef.value.validate()
  } catch {
    return
  }
  submitting.value = true
  try {
    const payload: UserPayload = {
      email: form.email,
      nickname: form.nickname,
      role: form.role,
      status: form.status,
    }
    if (editingId.value) {
      // 编辑：密码留空不修改
      if (form.password) payload.password = form.password
      await updateUser(editingId.value, payload)
      ElMessage.success('更新成功')
    } else {
      // 新建：必须传 username 和 password
      payload.username = form.username
      payload.password = form.password
      await createUser(payload)
      ElMessage.success('创建成功')
    }
    dialogVisible.value = false
    loadList()
  } catch (e: any) {
    ElMessage.error(e.message || '保存失败')
  } finally {
    submitting.value = false
  }
}

function canEdit(row: User) {
  return auth.canManageUsers && (row.role !== 'superadmin' || auth.isSuperAdmin)
}

async function handleStatusChange(row: User) {
  const disabling = row.status === 1
  const action = disabling ? '禁用' : '启用'
  const effect = disabling
    ? '禁用后该用户将无法登录。账号和历史记录会保留，管理员可重新启用。'
    : '启用后该用户可以使用原账号登录。'
  try {
    await ElMessageBox.confirm(
      `确定要${action}用户“${row.username}”吗？${effect}`,
      `${action}用户`,
      { type: disabling ? 'warning' : 'info', confirmButtonText: `确认${action}`, cancelButtonText: '取消' }
    )
  } catch {
    return
  }
  try {
    if (disabling) {
      await disableUser(row.id)
    } else {
      await updateUser(row.id, { status: 1 })
    }
    ElMessage.success(`用户已${action}`)
    loadList()
  } catch (e: any) {
    ElMessage.error(e.message || `${action}失败`)
  }
}

onMounted(loadList)
</script>

<template>
  <div class="app-container">
    <!-- 筛选栏 -->
    <el-card shadow="never" class="mb-16">
      <el-form :inline="true" :model="query" @submit.prevent="handleSearch">
        <el-form-item label="关键词">
          <el-input
            v-model="query.keyword as string"
            placeholder="用户名/邮箱"
            clearable
            style="width: 180px"
            @keyup.enter="handleSearch"
          />
        </el-form-item>
        <el-form-item label="角色">
          <el-select v-model="query.role" placeholder="全部" clearable style="width: 140px">
            <el-option v-for="o in roleOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="状态">
          <el-select v-model="query.status" placeholder="全部" clearable style="width: 120px">
            <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" :icon="Search" @click="handleSearch">搜索</el-button>
          <el-button :icon="Refresh" @click="handleReset">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <!-- 列表 -->
    <el-card shadow="never">
      <div class="flex-between mb-16">
        <span class="card-title">用户列表</span>
        <el-button v-if="auth.canManageUsers" type="primary" :icon="Plus" @click="handleCreate">新建用户</el-button>
      </div>
      <el-table :data="list" v-loading="loading" border stripe style="width: 100%">
        <el-table-column prop="id" label="ID" width="60" />
        <el-table-column prop="username" label="用户名" min-width="120" />
        <el-table-column prop="nickname" label="昵称" min-width="120" />
        <el-table-column prop="email" label="邮箱" min-width="180" show-overflow-tooltip />
        <el-table-column label="角色" width="100">
          <template #default="{ row }">
            <el-tag :type="roleMap[row.role as UserRole]?.type" size="small">
              {{ roleMap[row.role as UserRole]?.label || row.role }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="80">
          <template #default="{ row }">
            <el-tag :type="statusMap[row.status as number]?.type" size="small">
              {{ statusMap[row.status as number]?.label || row.status }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="最后登录" width="160">
          <template #default="{ row }">{{ formatDateTime(row.last_login_at) }}</template>
        </el-table-column>
        <el-table-column label="创建时间" width="160">
          <template #default="{ row }">{{ formatDateTime(row.create_time) }}</template>
        </el-table-column>
        <el-table-column label="操作" width="140" fixed="right">
          <template #default="{ row }">
            <el-button v-if="canEdit(row)" text type="primary" size="small" @click="handleEdit(row)">编辑</el-button>
            <el-button
              v-if="canEdit(row) && row.id !== auth.user?.id"
              text
              :type="row.status === 1 ? 'danger' : 'primary'"
              size="small"
              @click="handleStatusChange(row)"
            >{{ row.status === 1 ? '禁用' : '启用' }}</el-button>
          </template>
        </el-table-column>
      </el-table>

      <div class="pagination-wrapper">
        <el-pagination
          v-model:current-page="query.page"
          v-model:page-size="query.pageSize"
          :total="total"
          :page-sizes="[10, 20, 50, 100]"
          layout="total, sizes, prev, pager, next, jumper"
          @current-change="handlePageChange"
          @size-change="handleSizeChange"
        />
      </div>
    </el-card>

    <!-- 新建/编辑对话框 -->
    <el-dialog
      v-model="dialogVisible"
      :title="dialogTitle"
      width="480px"
    >
      <el-form
        ref="formRef"
        :model="form"
        :rules="rules"
        label-width="80px"
      >
        <el-form-item label="用户名" prop="username">
          <el-input
            v-model="form.username"
            :disabled="!!editingId"
            placeholder="请输入用户名"
          />
        </el-form-item>
        <el-form-item label="密码" prop="password">
          <el-input
            v-model="form.password"
            type="password"
            show-password
            :placeholder="editingId ? '留空表示不修改' : '请输入密码'"
          />
        </el-form-item>
        <el-form-item label="昵称">
          <el-input v-model="form.nickname" placeholder="请输入昵称" />
        </el-form-item>
        <el-form-item label="邮箱">
          <el-input v-model="form.email" placeholder="请输入邮箱" />
        </el-form-item>
        <el-form-item label="角色" prop="role">
          <el-select v-model="form.role" style="width: 100%">
            <el-option v-for="o in roleOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="状态" prop="status">
          <el-select v-model="form.status" :disabled="editingId === auth.user?.id" style="width: 100%">
            <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialogVisible = false">取消</el-button>
        <el-button type="primary" :loading="submitting" @click="handleSubmit">保存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<style scoped lang="scss">
.card-title {
  font-size: 16px;
  font-weight: 600;
}

.pagination-wrapper {
  margin-top: 16px;
  display: flex;
  justify-content: flex-end;
}
</style>
