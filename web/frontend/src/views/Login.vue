<script setup lang="ts">
// 登录页
// 支持三种流程：
//   1. 账号密码 + 可选验证码（系统开启 captcha_login 时）
//   2. 上述 + 2FA 第二步（系统开启 totp_login 且用户已绑定）
//   3. 跳转注册页（系统 register_mode 非 closed 时）
import { onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { User, Lock, Key, Picture } from '@element-plus/icons-vue'
import * as publicAuthApi from '@/api/publicAuth'
import type { PublicSettings } from '@/types'

const router = useRouter()
const route = useRoute()
const auth = useAuthStore()

// 公开系统设置（控制验证码 / 2FA / 注册入口显示）
const settings = ref<PublicSettings | null>(null)

// 当前步骤：1=账号密码，2=2FA 验证码
const step = ref<1 | 2>(1)

// 表单数据 - 第一步
const form = ref({
  username: '',
  password: '',
  captcha_code: '',
})

// 验证码
const captchaKey = ref('')
const captchaImg = ref('')

// 2FA 预认证令牌
const totpToken = ref('')
const totpCode = ref('')

const loading = ref(false)

// 拉取公开设置
async function loadSettings() {
  try {
    settings.value = await publicAuthApi.getPublicSettings()
  } catch (e) {
    // 拉取失败时不阻塞登录，默认按未开启处理
    settings.value = {
      register_mode: 'closed',
      captcha_login: '0',
      captcha_register: '0',
      totp_login: '0',
    }
  }
}

// 是否开启登录验证码
const captchaLoginEnabled = () => settings.value?.captcha_login === '1'

// 是否允许注册
const registerEnabled = () => settings.value?.register_mode !== 'closed'

// 拉取图形验证码
async function loadCaptcha() {
  if (!captchaLoginEnabled()) return
  try {
    const r = await publicAuthApi.getCaptcha()
    captchaKey.value = r.key
    captchaImg.value = r.img
    form.value.captcha_code = ''
  } catch (e) {
    // 忽略，用户可重试
  }
}

// 校验 redirect 参数，防止开放重定向
function sanitizeRedirect(redirect: unknown): string {
  if (typeof redirect !== 'string' || redirect === '') return '/dashboard'
  if (!redirect.startsWith('/') || redirect.startsWith('//')) return '/dashboard'
  if (redirect.toLowerCase().includes('javascript:')) return '/dashboard'
  return redirect
}

// 第一步：账号密码登录
async function handleLogin() {
  if (!form.value.username || !form.value.password) {
    ElMessage.warning('请输入用户名和密码')
    return
  }
  if (captchaLoginEnabled() && !form.value.captcha_code) {
    ElMessage.warning('请输入验证码')
    return
  }
  loading.value = true
  try {
    const r = await auth.login(
      form.value.username,
      form.value.password,
      captchaLoginEnabled() ? captchaKey.value : undefined,
      captchaLoginEnabled() ? form.value.captcha_code : undefined
    )
    if (r.totpRequired) {
      // 进入 2FA 第二步
      totpToken.value = r.totpToken
      totpCode.value = ''
      step.value = 2
      ElMessage.info('请输入两步验证码')
    } else {
      handleLoginSuccess(r.result.user?.must_change_password === true)
    }
  } catch (e: any) {
    ElMessage.error(e.message || '登录失败')
    // 失败刷新验证码
    loadCaptcha()
  } finally {
    loading.value = false
  }
}

// 第二步：2FA 验证码登录（支持 6 位动态码或 XXXX-XXXX 恢复码）
async function handleTotpLogin() {
  if (!totpCode.value) {
    ElMessage.warning('请输入两步验证码')
    return
  }
  const code = totpCode.value.trim()
  if (!/^\d{6}$/.test(code) && !/^[A-Za-z0-9-]{4,12}$/.test(code)) {
    ElMessage.warning('请输入 6 位动态验证码或恢复码')
    return
  }
  loading.value = true
  try {
    const result = await auth.loginTotp(totpToken.value, code)
    handleLoginSuccess(result.user?.must_change_password === true)
  } catch (e: any) {
    ElMessage.error(e.message || '验证码错误')
  } finally {
    loading.value = false
  }
}

// 登录成功统一处理
function handleLoginSuccess(mustChangePassword?: boolean) {
  ElMessage.success('登录成功')
  if (mustChangePassword) {
    router.push('/change-password')
    return
  }
  const redirect = sanitizeRedirect(route.query.redirect)
  router.push(redirect)
}

// 返回第一步
function backToStep1() {
  step.value = 1
  totpToken.value = ''
  totpCode.value = ''
  loadCaptcha()
}

// 跳转注册页
function goRegister() {
  router.push('/register')
}

onMounted(() => {
  loadSettings().then(() => {
    loadCaptcha()
  })
})
</script>

<template>
  <div class="login-page">
    <el-card class="login-card" shadow="always">
      <div class="login-title">XFrp 管理后台</div>
      <div class="login-subtitle">FRP 服务可视化管理平台</div>

      <!-- 第一步：账号密码 + 可选验证码 -->
      <template v-if="step === 1">
        <el-form
          :model="form"
          size="large"
          @submit.prevent="handleLogin"
        >
          <el-form-item>
            <el-input
              v-model="form.username"
              placeholder="请输入用户名"
              :prefix-icon="User"
              clearable
            />
          </el-form-item>
          <el-form-item>
            <el-input
              v-model="form.password"
              type="password"
              placeholder="请输入密码"
              :prefix-icon="Lock"
              show-password
              @keyup.enter="handleLogin"
            />
          </el-form-item>
          <el-form-item v-if="captchaLoginEnabled()">
            <div class="captcha-row">
              <el-input
                v-model="form.captcha_code"
                placeholder="请输入验证码"
                :prefix-icon="Key"
                maxlength="4"
                @keyup.enter="handleLogin"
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
              class="login-btn"
              @click="handleLogin"
            >
              登 录
            </el-button>
          </el-form-item>
        </el-form>
        <div class="login-footer">
          <span v-if="!registerEnabled()" class="login-tip">请联系管理员获取账号</span>
          <el-button v-else type="primary" link @click="goRegister">没有账号？立即注册</el-button>
        </div>
      </template>

      <!-- 第二步：2FA 验证码 -->
      <template v-else>
        <el-form
          size="large"
          @submit.prevent="handleTotpLogin"
        >
          <div class="totp-tip">
            请输入验证器生成的 6 位动态验证码；验证器丢失时也可输入恢复码（XXXX-XXXX）
          </div>
          <el-form-item>
            <el-input
              v-model="totpCode"
              placeholder="6 位动态验证码或恢复码"
              :prefix-icon="Key"
              maxlength="9"
              @keyup.enter="handleTotpLogin"
            />
          </el-form-item>
          <el-form-item>
            <el-button
              type="primary"
              :loading="loading"
              class="login-btn"
              @click="handleTotpLogin"
            >
              验 证
            </el-button>
          </el-form-item>
          <el-form-item>
            <el-button class="login-btn" @click="backToStep1">返 回</el-button>
          </el-form-item>
        </el-form>
      </template>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.login-page {
  min-height: 100vh;
  display: flex;
  align-items: center;
  justify-content: center;
  background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
}

.login-card {
  width: 400px;
  padding: 20px 16px 8px;
}

.login-title {
  text-align: center;
  font-size: 24px;
  font-weight: 600;
  color: #303133;
  margin-bottom: 8px;
}

.login-subtitle {
  text-align: center;
  font-size: 13px;
  color: #909399;
  margin-bottom: 24px;
}

.login-btn {
  width: 100%;
}

.login-tip {
  font-size: 12px;
  color: #c0c4cc;
}

.login-footer {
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

.totp-tip {
  font-size: 13px;
  color: #606266;
  margin-bottom: 16px;
  line-height: 1.6;
  text-align: center;
}
</style>
