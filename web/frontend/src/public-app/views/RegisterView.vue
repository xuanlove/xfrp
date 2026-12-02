<script setup lang="ts">
// 前台注册页（复用后端 /api/auth/register 接口）
// 支持三种注册模式：open 开放注册 / invite 邀请注册（必填邀请码） / closed 关闭注册
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { register, getCaptcha, fetchPublicSettings, type PublicSettings, type RegisterPayload } from '../api'

const router = useRouter()
const submitting = ref(false)
const settings = ref<PublicSettings | null>(null)

const form = reactive<RegisterPayload>({
  username: '',
  password: '',
  email: '',
  nickname: '',
  captcha_key: '',
  captcha_code: '',
  invite_code: '',
})

const captchaKey = ref('')
const captchaImg = ref('')
const confirmPassword = ref('')

const registerMode = computed(() => settings.value?.register_mode ?? 'closed')
const isInviteMode = computed(() => registerMode.value === 'invite')
const isClosed = computed(() => registerMode.value === 'closed')
const captchaRegisterEnabled = computed(() => settings.value?.captcha_register === '1')

async function loadSettings() {
  try {
    settings.value = await fetchPublicSettings()
  } catch {
    settings.value = null
  }
}

async function loadCaptcha() {
  if (!captchaRegisterEnabled.value) return
  try {
    const r = await getCaptcha()
    captchaKey.value = r.key
    captchaImg.value = r.img
    form.captcha_code = ''
  } catch {
    // 忽略，用户可点击刷新重试
  }
}

// 前端表单校验（与后端 /api/auth/register 规则一致）
function validate(): string | null {
  if (isClosed.value) return '系统已关闭注册'
  if (!form.username) return '请输入用户名'
  if (!/^[A-Za-z0-9_]{3,32}$/.test(form.username)) {
    return '用户名仅支持 3-32 位字母数字下划线'
  }
  if (!form.password) return '请输入密码'
  if (form.password.length < 8) return '密码长度不能少于 8 位'
  if (!/[a-z]/.test(form.password) || !/[A-Z]/.test(form.password) || !/[0-9]/.test(form.password)) {
    return '密码必须包含大小写字母和数字'
  }
  if (form.password !== confirmPassword.value) {
    return '两次输入的密码不一致'
  }
  if (form.email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email)) {
    return '邮箱格式不正确'
  }
  if (isInviteMode.value && !form.invite_code) {
    return '请输入邀请码'
  }
  if (captchaRegisterEnabled.value && !form.captcha_code) {
    return '请输入验证码'
  }
  return null
}

async function handleRegister() {
  const err = validate()
  if (err) {
    ElMessage.warning(err)
    return
  }
  submitting.value = true
  try {
    await register({
      username: form.username,
      password: form.password,
      email: form.email || undefined,
      nickname: form.nickname || undefined,
      invite_code: isInviteMode.value ? form.invite_code : undefined,
      captcha_key: captchaRegisterEnabled.value ? captchaKey.value : undefined,
      captcha_code: captchaRegisterEnabled.value ? form.captcha_code : undefined,
    })
    ElMessage.success('注册成功，请登录')
    router.push('/login')
  } catch (e: any) {
    ElMessage.error(e.message || '注册失败')
    loadCaptcha()
  } finally {
    submitting.value = false
  }
}

onMounted(async () => {
  await loadSettings()
  await loadCaptcha()
})
</script>

<template>
  <div class="register-view">
    <el-card shadow="never" class="register-card">
      <template #header>
        <div class="register-header">
          <h2 class="register-header__title">注册账号</h2>
          <p class="register-header__desc">注册后即可提交公共节点</p>
        </div>
      </template>

      <el-alert
        v-if="isClosed"
        type="warning"
        :closable="false"
        show-icon
        style="margin-bottom: 16px"
      >
        <template #title>系统已关闭注册，如需账号请联系管理员</template>
      </el-alert>

      <el-form label-width="0" :disabled="isClosed" @submit.prevent="handleRegister">
        <el-form-item>
          <el-input
            v-model="form.username"
            placeholder="用户名（3-32 位字母数字下划线）"
            size="large"
            @keyup.enter="handleRegister"
          />
        </el-form-item>
        <el-form-item>
          <el-input
            v-model="form.password"
            type="password"
            show-password
            placeholder="密码（≥8 位，含大小写字母和数字）"
            size="large"
          />
        </el-form-item>
        <el-form-item>
          <el-input
            v-model="confirmPassword"
            type="password"
            show-password
            placeholder="确认密码"
            size="large"
            @keyup.enter="handleRegister"
          />
        </el-form-item>
        <el-form-item>
          <el-input v-model="form.email" placeholder="邮箱（选填）" size="large" />
        </el-form-item>
        <el-form-item>
          <el-input v-model="form.nickname" placeholder="昵称（选填）" size="large" />
        </el-form-item>
        <el-form-item v-if="isInviteMode">
          <el-input
            v-model="form.invite_code"
            placeholder="邀请码"
            size="large"
            @keyup.enter="handleRegister"
          />
        </el-form-item>
        <el-form-item v-if="captchaRegisterEnabled">
          <div class="captcha-row">
            <el-input
              v-model="form.captcha_code"
              placeholder="验证码"
              size="large"
              @keyup.enter="handleRegister"
            />
            <img
              v-if="captchaImg"
              :src="captchaImg"
              class="captcha-img"
              alt="验证码"
              title="点击刷新"
              @click="loadCaptcha"
            />
          </div>
        </el-form-item>
        <el-form-item>
          <el-button
            type="primary"
            size="large"
            style="width: 100%"
            :loading="submitting"
            :disabled="isClosed"
            @click="handleRegister"
          >
            注册
          </el-button>
        </el-form-item>
      </el-form>

      <div class="register-footer">
        已有账号？<router-link to="/login" class="register-footer__link">返回登录</router-link>
      </div>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.register-view {
  max-width: 400px;
  margin: 0 auto;
}

.register-header {
  &__title {
    margin: 0 0 8px;
    font-size: 20px;
    font-weight: 600;
    color: #303133;
  }

  &__desc {
    margin: 0;
    font-size: 14px;
    color: #909399;
    line-height: 1.5;
  }
}

.captcha-row {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;

  .captcha-img {
    width: 120px;
    height: 40px;
    border: 1px solid #dcdfe6;
    border-radius: 4px;
    cursor: pointer;
    flex-shrink: 0;
  }
}

.register-footer {
  text-align: center;
  font-size: 14px;
  color: #606266;

  &__link {
    color: #409eff;
    text-decoration: none;

    &:hover {
      text-decoration: underline;
    }
  }
}
</style>
