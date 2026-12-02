<script setup lang="ts">
// 前台登录页（复用后台登录接口，登录后提交公共节点）
// 系统开启 captcha_login 时需输入图形验证码
import { onMounted, reactive, ref } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { login, getCaptcha, fetchPublicSettings, type PublicSettings } from '../api'
import { setUser, setSessionHint } from '../auth'

const router = useRouter()
const route = useRoute()
const submitting = ref(false)

const settings = ref<PublicSettings | null>(null)

const form = reactive({
  username: '',
  password: '',
  captcha_code: '',
})

const captchaKey = ref('')
const captchaImg = ref('')

// 是否开启登录验证码
const captchaLoginEnabled = () => settings.value?.captcha_login === '1'

async function loadSettings() {
  try {
    settings.value = await fetchPublicSettings()
  } catch {
    settings.value = null
  }
}

async function loadCaptcha() {
  if (!captchaLoginEnabled()) return
  try {
    const r = await getCaptcha()
    captchaKey.value = r.key
    captchaImg.value = r.img
    form.captcha_code = ''
  } catch {
    // 忽略，用户可点击刷新重试
  }
}

// 校验 redirect 参数，防止开放重定向
function sanitizeRedirect(redirect: unknown): string {
  if (typeof redirect !== 'string' || redirect === '') return '/'
  if (!redirect.startsWith('/') || redirect.startsWith('//')) return '/'
  if (redirect.toLowerCase().includes('javascript:')) return '/'
  return redirect
}

async function handleLogin() {
  if (!form.username || !form.password) {
    ElMessage.warning('请输入用户名和密码')
    return
  }
  if (captchaLoginEnabled() && !form.captcha_code) {
    ElMessage.warning('请输入验证码')
    return
  }
  submitting.value = true
  try {
    const result = await login(
      form.username,
      form.password,
      captchaLoginEnabled() ? captchaKey.value : undefined,
      captchaLoginEnabled() ? form.captcha_code : undefined
    )
    if (result.requires_totp) {
      ElMessage.warning('该账号启用了两步验证，请前往管理后台完成登录')
      return
    }
    if (!result.user || !result.expires_in) {
      ElMessage.error('登录响应异常，请重试')
      return
    }
    // JWT 已由后端写入 httpOnly Cookie，此处仅记录非敏感提示与用户信息
    setSessionHint(result.expires_in)
    setUser(result.user)
    ElMessage.success('登录成功')
    router.push(sanitizeRedirect(route.query.redirect))
  } catch (e: any) {
    ElMessage.error(e.message || '登录失败')
    // 失败刷新验证码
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
  <div class="login-view">
    <el-card shadow="never" class="login-card">
      <template #header>
        <div class="login-header">
          <h2 class="login-header__title">登录</h2>
          <p class="login-header__desc">登录后即可提交公共节点</p>
        </div>
      </template>

      <el-form label-width="0" @submit.prevent="handleLogin">
        <el-form-item>
          <el-input
            v-model="form.username"
            placeholder="用户名"
            size="large"
            @keyup.enter="handleLogin"
          />
        </el-form-item>
        <el-form-item>
          <el-input
            v-model="form.password"
            type="password"
            show-password
            placeholder="密码"
            size="large"
            @keyup.enter="handleLogin"
          />
        </el-form-item>
        <el-form-item v-if="captchaLoginEnabled()">
          <div class="captcha-row">
            <el-input
              v-model="form.captcha_code"
              placeholder="验证码"
              size="large"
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
          </div>
        </el-form-item>
        <el-form-item>
          <el-button
            type="primary"
            size="large"
            style="width: 100%"
            :loading="submitting"
            @click="handleLogin"
          >
            登录
          </el-button>
        </el-form-item>
      </el-form>

      <div class="login-footer">
        <template v-if="settings && settings.register_mode !== 'closed'">
          还没有账号？<router-link to="/register" class="login-footer__link">立即注册</router-link>
        </template>
        <template v-else>
          <span class="login-footer__closed">系统未开放注册，如需账号请联系管理员</span>
        </template>
      </div>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.login-view {
  max-width: 400px;
  margin: 0 auto;
}

.login-header {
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

.login-footer {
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

  &__closed {
    color: #909399;
  }
}
</style>
