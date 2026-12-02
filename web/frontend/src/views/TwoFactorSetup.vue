<script setup lang="ts">
// 2FA TOTP 绑定/解绑页
// 流程：
//   1. 未绑定时：调用 totpSetup 获取密钥与 otpauth URI，渲染二维码
//   2. 用户扫描二维码或手动输入密钥后，输入 6 位验证码确认绑定
//   3. 已绑定时：显示解绑按钮，需输入当前验证码或登录密码解绑
import { computed, nextTick, onMounted, ref } from 'vue'
import QRCode from 'qrcode'
import { useAuthStore } from '@/stores/auth'
import * as authApi from '@/api/auth'
import type { TotpSetupResult } from '@/types'

const auth = useAuthStore()

// setup 数据
const setupData = ref<TotpSetupResult | null>(null)
const qrDataUrl = ref('')
const confirmCode = ref('')
const setupLoading = ref(false)
const confirmLoading = ref(false)

// 绑定成功后的一次性恢复码
const recoveryCodes = ref<string[]>([])
const recoveryDialogVisible = ref(false)

// 解绑
const disableDialogVisible = ref(false)
const disableMode = ref<'totp' | 'password'>('totp')
const disableTotpCode = ref('')
const disablePassword = ref('')
const disableLoading = ref(false)

// 是否已绑定 2FA
const isBound = computed(() => auth.totpEnabled)

// 拉取 setup 信息
async function loadSetup() {
  if (isBound.value) return
  setupLoading.value = true
  try {
    const data = await authApi.totpSetup()
    setupData.value = data
    // 生成二维码
    qrDataUrl.value = await QRCode.toDataURL(data.uri, {
      width: 240,
      margin: 1,
      color: { dark: '#000000', light: '#ffffff' },
    })
  } catch (e: any) {
    ElMessage.error(e.message || '获取 2FA 绑定信息失败')
  } finally {
    setupLoading.value = false
  }
}

// 确认绑定
async function handleConfirm() {
  if (!/^\d{6}$/.test(confirmCode.value)) {
    ElMessage.warning('请输入 6 位验证码')
    return
  }
  confirmLoading.value = true
  try {
    const result = await authApi.totpConfirm(confirmCode.value)
    ElMessage.success('2FA 绑定成功')
    // 恢复码仅此一次返回，弹窗展示并提示保存
    if (result?.recovery_codes?.length) {
      recoveryCodes.value = result.recovery_codes
      recoveryDialogVisible.value = true
    }
    // 刷新用户信息
    await auth.fetchProfile()
    // 重置表单
    confirmCode.value = ''
    setupData.value = null
    qrDataUrl.value = ''
  } catch (e: any) {
    ElMessage.error(e.message || '验证码错误，绑定失败')
  } finally {
    confirmLoading.value = false
  }
}

// 复制全部恢复码
async function copyRecoveryCodes() {
  try {
    await navigator.clipboard.writeText(recoveryCodes.value.join('\n'))
    ElMessage.success('恢复码已复制，请保存到安全位置')
  } catch (e: any) {
    ElMessage.error('复制失败，请手动选择文本复制')
  }
}

// 复制密钥
async function copySecret() {
  if (!setupData.value) return
  try {
    await navigator.clipboard.writeText(setupData.value.secret)
    ElMessage.success('密钥已复制')
  } catch (e) {
    ElMessage.error('复制失败，请手动选择文本复制')
  }
}

// 打开解绑对话框
function openDisableDialog() {
  disableMode.value = 'totp'
  disableTotpCode.value = ''
  disablePassword.value = ''
  disableDialogVisible.value = true
  nextTick()
}

// 解绑
async function handleDisable() {
  if (disableMode.value === 'totp') {
    if (!/^\d{6}$/.test(disableTotpCode.value)) {
      ElMessage.warning('请输入 6 位验证码')
      return
    }
  } else {
    if (!disablePassword.value) {
      ElMessage.warning('请输入登录密码')
      return
    }
  }
  disableLoading.value = true
  try {
    const payload =
      disableMode.value === 'totp'
        ? { totp_code: disableTotpCode.value }
        : { password: disablePassword.value }
    await authApi.totpDisable(payload)
    ElMessage.success('2FA 已解绑，请重新登录')
    disableDialogVisible.value = false
    // 解绑后后端会撤销当前 token，跳转登录
    await auth.logout()
    window.location.href = '/login'
  } catch (e: any) {
    ElMessage.error(e.message || '解绑失败')
  } finally {
    disableLoading.value = false
  }
}

onMounted(() => {
  if (!isBound.value) {
    loadSetup()
  }
})
</script>

<template>
  <div class="twofa-page">
    <el-card shadow="never" class="twofa-card">
      <template #header>
        <div class="card-header">
          <span>两步验证（2FA / TOTP）</span>
          <el-tag v-if="isBound" type="success">已启用</el-tag>
          <el-tag v-else type="info">未启用</el-tag>
        </div>
      </template>

      <!-- 未绑定：显示二维码与确认 -->
      <div v-if="!isBound" v-loading="setupLoading" class="setup-area">
        <div v-if="setupData" class="setup-content">
          <div class="qr-wrap">
            <img v-if="qrDataUrl" :src="qrDataUrl" alt="2FA 二维码" class="qr-img" />
            <div class="qr-tip">使用 Google/Microsoft Authenticator 扫描二维码</div>
          </div>
          <el-divider direction="vertical" class="divider" />
          <div class="manual-area">
            <div class="manual-label">无法扫描？手动输入密钥：</div>
            <div class="secret-row">
              <code class="secret-text">{{ setupData.secret }}</code>
              <el-button size="small" type="primary" link @click="copySecret">复制</el-button>
            </div>
            <div class="manual-tip">账号：{{ setupData.account }}</div>
          </div>
        </div>

        <el-divider content-position="left">输入验证码完成绑定</el-divider>

        <div class="confirm-area">
          <el-input
            v-model="confirmCode"
            placeholder="请输入验证器中的 6 位验证码"
            maxlength="6"
            inputmode="numeric"
            size="large"
            style="max-width: 320px"
            @keyup.enter="handleConfirm"
          />
          <el-button
            type="primary"
            size="large"
            :loading="confirmLoading"
            :disabled="!setupData"
            @click="handleConfirm"
          >
            确认绑定
          </el-button>
        </div>

        <el-alert
          type="info"
          :closable="false"
          show-icon
          style="margin-top: 16px"
        >
          <template #title>
            绑定后将生成 10 个一次性恢复码：验证器丢失时可用任一恢复码登录（每个仅可使用一次）。请妥善保管，恢复码不会再次显示。
          </template>
        </el-alert>
      </div>

      <!-- 已绑定：显示解绑按钮 -->
      <div v-else class="bound-area">
        <el-alert
          type="success"
          :closable="false"
          show-icon
          title="已启用两步验证"
          description="登录时需要输入验证器生成的 6 位动态验证码。"
        />
        <div class="actions">
          <el-button type="danger" @click="openDisableDialog">解绑两步验证</el-button>
        </div>
      </div>
    </el-card>

    <!-- 恢复码对话框（绑定成功后仅显示一次） -->
    <el-dialog
      v-model="recoveryDialogVisible"
      title="2FA 恢复码（仅显示一次）"
      width="480px"
      :close-on-click-modal="false"
    >
      <el-alert
        type="warning"
        :closable="false"
        show-icon
        style="margin-bottom: 16px"
        title="请立即保存这些恢复码"
        description="验证器丢失或无法生成验证码时，可使用任一恢复码完成登录（每个恢复码仅可使用一次）。关闭此对话框后将无法再次查看。"
      />
      <div class="recovery-codes">
        <code v-for="code in recoveryCodes" :key="code" class="recovery-code">{{ code }}</code>
      </div>
      <template #footer>
        <el-button type="primary" @click="copyRecoveryCodes">复制全部</el-button>
        <el-button @click="recoveryDialogVisible = false">我已保存</el-button>
      </template>
    </el-dialog>

    <!-- 解绑对话框 -->
    <el-dialog
      v-model="disableDialogVisible"
      title="解绑两步验证"
      width="440px"
      :close-on-click-modal="false"
    >
      <el-radio-group v-model="disableMode" style="margin-bottom: 16px">
        <el-radio value="totp">使用验证码解绑</el-radio>
        <el-radio value="password">使用登录密码解绑</el-radio>
      </el-radio-group>
      <el-form size="large">
        <el-form-item v-if="disableMode === 'totp'">
          <el-input
            v-model="disableTotpCode"
            placeholder="请输入当前 6 位验证码"
            maxlength="6"
            inputmode="numeric"
          />
        </el-form-item>
        <el-form-item v-else>
          <el-input
            v-model="disablePassword"
            type="password"
            placeholder="请输入登录密码"
            show-password
          />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="disableDialogVisible = false">取消</el-button>
        <el-button
          type="danger"
          :loading="disableLoading"
          @click="handleDisable"
        >
          确认解绑
        </el-button>
      </template>
    </el-dialog>
  </div>
</template>

<style scoped lang="scss">
.twofa-page {
  max-width: 800px;
  margin: 0 auto;
}

.twofa-card {
  .card-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-weight: 600;
  }
}

.setup-content {
  display: flex;
  align-items: flex-start;
  gap: 24px;
  flex-wrap: wrap;
}

.qr-wrap {
  text-align: center;
}

.qr-img {
  width: 240px;
  height: 240px;
  border: 1px solid #ebeef5;
  border-radius: 4px;
}

.qr-tip {
  font-size: 12px;
  color: #909399;
  margin-top: 8px;
}

.divider {
  height: 240px;
}

.manual-area {
  flex: 1;
  min-width: 240px;
}

.manual-label {
  font-size: 13px;
  color: #606266;
  margin-bottom: 8px;
}

.secret-row {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
}

.secret-text {
  flex: 1;
  font-family: 'Courier New', monospace;
  font-size: 13px;
  background: #f5f7fa;
  padding: 8px 12px;
  border-radius: 4px;
  word-break: break-all;
  user-select: all;
}

.manual-tip {
  font-size: 12px;
  color: #909399;
}

.confirm-area {
  display: flex;
  gap: 12px;
  align-items: center;
  flex-wrap: wrap;
}

.bound-area {
  .actions {
    margin-top: 16px;
  }
}

.recovery-codes {
  display: grid;
  grid-template-columns: repeat(2, 1fr);
  gap: 8px;
}

.recovery-code {
  font-family: 'Courier New', monospace;
  font-size: 14px;
  text-align: center;
  background: #f5f7fa;
  padding: 8px 12px;
  border-radius: 4px;
  user-select: all;
}
</style>
