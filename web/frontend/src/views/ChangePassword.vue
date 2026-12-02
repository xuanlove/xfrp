<script setup lang="ts">
// 修改密码页（支持强制改密）
import { reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { changePassword } from '@/api/auth'
import { Lock } from '@element-plus/icons-vue'

const router = useRouter()
const auth = useAuthStore()

const formRef = ref()
const form = reactive({
  old_password: '',
  new_password: '',
  confirm_password: '',
})
const loading = ref(false)

// 新密码强度校验：至少 8 位，需包含大写字母、小写字母和数字
function validateNewPassword(_r: any, value: string, cb: (e?: Error) => void) {
  if (!value) {
    cb(new Error('请输入新密码'))
    return
  }
  if (value.length < 8) {
    cb(new Error('密码至少 8 位'))
    return
  }
  if (!/[A-Z]/.test(value)) {
    cb(new Error('密码需包含大写字母'))
    return
  }
  if (!/[a-z]/.test(value)) {
    cb(new Error('密码需包含小写字母'))
    return
  }
  if (!/[0-9]/.test(value)) {
    cb(new Error('密码需包含数字'))
    return
  }
  cb()
}

// 确认密码校验
function validateConfirmPassword(_r: any, value: string, cb: (e?: Error) => void) {
  if (!value) {
    cb(new Error('请再次输入新密码'))
    return
  }
  if (value !== form.new_password) {
    cb(new Error('两次输入的密码不一致'))
    return
  }
  cb()
}

const rules = {
  old_password: [{ required: true, message: '请输入旧密码', trigger: 'blur' }],
  new_password: [{ required: true, validator: validateNewPassword, trigger: 'blur' }],
  confirm_password: [{ required: true, validator: validateConfirmPassword, trigger: 'blur' }],
}

async function handleSubmit() {
  if (!formRef.value) return
  try {
    await formRef.value.validate()
  } catch {
    return
  }
  loading.value = true
  try {
    await changePassword(form.old_password, form.new_password)
    ElMessage.success('密码修改成功')
    // 清除强制改密标志
    auth.clearMustChangePassword()
    router.push('/dashboard')
  } catch (e: any) {
    ElMessage.error(e.message || '密码修改失败')
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <div class="change-pwd-page">
    <el-card class="change-pwd-card" shadow="always">
      <div class="change-pwd-title">修改密码</div>
      <div class="change-pwd-subtitle">为了账户安全，请先修改初始密码</div>
      <el-form
        ref="formRef"
        :model="form"
        :rules="rules"
        size="large"
        label-width="0"
        @submit.prevent="handleSubmit"
      >
        <el-form-item prop="old_password">
          <el-input
            v-model="form.old_password"
            type="password"
            placeholder="请输入旧密码"
            :prefix-icon="Lock"
            show-password
          />
        </el-form-item>
        <el-form-item prop="new_password">
          <el-input
            v-model="form.new_password"
            type="password"
            placeholder="新密码（至少8位，含大小写字母和数字）"
            :prefix-icon="Lock"
            show-password
          />
        </el-form-item>
        <el-form-item prop="confirm_password">
          <el-input
            v-model="form.confirm_password"
            type="password"
            placeholder="请再次输入新密码"
            :prefix-icon="Lock"
            show-password
            @keyup.enter="handleSubmit"
          />
        </el-form-item>
        <el-form-item>
          <el-button
            type="primary"
            :loading="loading"
            class="change-pwd-btn"
            @click="handleSubmit"
          >
            确认修改
          </el-button>
        </el-form-item>
      </el-form>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.change-pwd-page {
  min-height: 100vh;
  display: flex;
  align-items: center;
  justify-content: center;
  background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
}

.change-pwd-card {
  width: 420px;
  padding: 20px 16px 8px;
}

.change-pwd-title {
  text-align: center;
  font-size: 24px;
  font-weight: 600;
  color: #303133;
  margin-bottom: 8px;
}

.change-pwd-subtitle {
  text-align: center;
  font-size: 13px;
  color: #909399;
  margin-bottom: 24px;
}

.change-pwd-btn {
  width: 100%;
}
</style>
