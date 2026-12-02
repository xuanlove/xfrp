<script setup lang="ts">
// 用户注册页
// 支持三种注册模式：
//   - open    开放注册
//   - invite  邀请注册（必填邀请码）
//   - closed  关闭注册（前端展示提示，按钮禁用）
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { User, Lock, Key, Message, Picture } from '@element-plus/icons-vue'
import * as publicAuthApi from '@/api/publicAuth'
import type { PublicSettings, RegisterPayload } from '@/types'

const router = useRouter()

const settings = ref<PublicSettings | null>(null)
const loading = ref(false)

const form = ref<RegisterPayload>({
  username: '',
  password: '',
  email: '',
  nickname: '',
  captcha_key: '',
  captcha_code: '',
  invite_code: '',
})

// 验证码
const captchaKey = ref('')
const captchaImg = ref('')

// 确认密码
const confirmPassword = ref('')

// 模式判断
const registerMode = computed(() => settings.value?.register_mode ?? 'closed')
const isInviteMode = computed(() => registerMode.value === 'invite')
const isOpenMode = computed(() => registerMode.value === 'open')
const isClosed = computed(() => registerMode.value === 'closed')

const captchaRegisterEnabled = computed(
  () => settings.value?.captcha_register === '1'
)

// 加载公开设置
async function loadSettings() {
  try {
    settings.value = await publicAuthApi.getPublicSettings()
  } catch (e) {
    settings.value = {
      register_mode: 'closed',
      captcha_login: '0',
      captcha_register: '0',
      totp_login: '0',
    }
  }
}

// 加载验证码
async function loadCaptcha() {
  if (!captchaRegisterEnabled.value) return
  try {
    const r = await publicAuthApi.getCaptcha()
    captchaKey.value = r.key
    captchaImg.value = r.img
    form.value.captcha_code = ''
  } catch (e) {
    // ignore
  }
}

// 表单校验
function validate(): string | null {
  if (isClosed.value) return '系统已关闭注册'
  if (!form.value.username) return '请输入用户名'
  if (!/^[A-Za-z0-9_]{3,32}$/.test(form.value.username)) {
    return '用户名仅支持 3-32 位字母数字下划线'
  }
  if (!form.value.password) return '请输入密码'
  if (form.value.password.length < 8) return '密码长度不能少于 8 位'
  if (!/[a-z]/.test(form.value.password) || !/[A-Z]/.test(form.value.password) || !/[0-9]/.test(form.value.password)) {
    return '密码必须包含大小写字母和数字'
  }
  if (form.value.password !== confirmPassword.value) {
    return '两次输入的密码不一致'
  }
  if (form.value.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.value.email)) {
    return '邮箱格式不正确'
  }
  if (isInviteMode.value && !form.value.invite_code) {
    return '请输入邀请码'
  }
  if (captchaRegisterEnabled.value && !form.value.captcha_code) {
    return '请输入验证码'
  }
  return null
}

// 提交注册
async function handleRegister() {
  const err = validate()
  if (err) {
    ElMessage.warning(err)
    return
  }
  loading.value = true
  try {
    const payload: RegisterPayload = {
      username: form.value.username,
      password: form.value.password,
      email: form.value.email || undefined,
      nickname: form.value.nickname || undefined,
      invite_code: isInviteMode.value ? form.value.invite_code : undefined,
      captcha_key: captchaRegisterEnabled.value ? captchaKey.value : undefined,
      captcha_code: captchaRegisterEnabled.value ? form.value.captcha_code : undefined,
    }
    await publicAuthApi.register(payload)
    ElMessage.success('注册成功，请登录')
    router.push('/login')
  } catch (e: any) {
    ElMessage.error(e.message || '注册失败')
    loadCaptcha()
  } finally {
    loading.value = false
  }
}

function goLogin() {
  router.push('/login')
}

onMounted(() => {
  loadSettings().then(() => {
    loadCaptcha()
  })
})
</script>

<template>
  <div class="register-page">
    <el-card class="register-card" shadow="always">
      <div class="register-title">注册账号</div>
      <div class="register-subtitle">XFrp 管理后台</div>

      <el-alert
        v-if="isClosed"
        title="系统已关闭注册，请联系管理员获取账号"
        type="warning"
        :closable="false"
        show-icon
        style="margin-bottom: 16px"
      />

      <el-form
        :model="form"
        size="large"
        :disabled="isClosed"
        @submit.prevent="handleRegister"
      >
        <el-form-item>
          <el-input
            v-model="form.username"
            placeholder="用户名（3-32 位字母数字下划线）"
            :prefix-icon="User"
            clearable
          />
        </el-form-item>
        <el-form-item>
          <el-input
            v-model="form.password"
            type="password"
            placeholder="密码（≥8 位，含大小写字母和数字）"
            :prefix-icon="Lock"
            show-password
          />
        </el-form-item>
        <el-form-item>
          <el-input
            v-model="confirmPassword"
            type="password"
            placeholder="确认密码"
            :prefix-icon="Lock"
            show-password
          />
        </el-form-item>
        <el-form-item>
          <el-input
            v-model="form.email"
            placeholder="邮箱（选填）"
            :prefix-icon="Message"
            clearable
          />
        </el-form-item>
        <el-form-item>
          <el-input
            v-model="form.nickname"
            placeholder="昵称（选填）"
            :prefix-icon="User"
            clearable
          />
        </el-form-item>
        <el-form-item v-if="isInviteMode">
          <el-input
            v-model="form.invite_code"
            placeholder="邀请码"
            :prefix-icon="Key"
            clearable
          />
        </el-form-item>
        <el-form-item v-if="captchaRegisterEnabled">
          <div class="captcha-row">
            <el-input
              v-model="form.captcha_code"
              placeholder="请输入验证码"
              :prefix-icon="Key"
              maxlength="4"
            />
            <img
              v-if="captchaImg"
              :src="captchaImg"
              class="captcha-img"
              alt="验证码"
              title="点击刷新"
              @click="loadCaptcha"
            />
            <el-button
              v-else
              :icon="Picture"
              circle
              @click="loadCaptcha"
            />
          </div>
        </el-form-item>
        <el-form-item>
          <el-button
            type="primary"
            :loading="loading"
            :disabled="isClosed"
            class="register-btn"
            @click="handleRegister"
          >
            注 册
          </el-button>
        </el-form-item>
      </el-form>
      <div class="register-footer">
        <el-button type="primary" link @click="goLogin">已有账号？返回登录</el-button>
      </div>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.register-page {
  min-height: 100vh;
  display: flex;
  align-items: center;
  justify-content: center;
  background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
}

.register-card {
  width: 420px;
  padding: 20px 16px 8px;
}

.register-title {
  text-align: center;
  font-size: 24px;
  font-weight: 600;
  color: #303133;
  margin-bottom: 8px;
}

.register-subtitle {
  text-align: center;
  font-size: 13px;
  color: #909399;
  margin-bottom: 24px;
}

.register-btn {
  width: 100%;
}

.register-footer {
  text-align: center;
  margin-top: 8px;
}

.captcha-row {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;

  .el-input {
    flex: 1;
  }

  .captcha-img {
    height: 40px;
    width: 120px;
    cursor: pointer;
    border-radius: 4px;
    border: 1px solid #dcdfe6;
  }
}
</style>
