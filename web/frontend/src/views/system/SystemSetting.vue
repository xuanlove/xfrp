<script setup lang="ts">
// 系统设置页
// 仅 superadmin 可访问
// 配置项：
//   - register_mode         注册模式
//   - captcha_login         登录验证码开关
//   - captcha_register      注册验证码开关
//   - totp_login            登录 2FA 开关
//   - register_default_role 新注册用户默认角色
import { onMounted, reactive, ref } from 'vue'
import { Refresh } from '@element-plus/icons-vue'
import { listSettings, updateSettings, uploadFavicon, removeFavicon, testAiConnection } from '@/api/setting'
import type { AiTestResult, RegisterMode, SettingUpdatePayload } from '@/types'

const loading = ref(false)
const saving = ref(false)
const faviconUrl = ref('')
const faviconUploading = ref(false)
const hasAiApiKey = ref(false)
const hasSmtpPassword = ref(false)
const aiTesting = ref(false)
const aiTestResult = ref<AiTestResult | null>(null)

const form = reactive({
  register_mode: 'closed' as RegisterMode,
  captcha_login: false,
  captcha_register: false,
  totp_login: false,
  register_default_role: 'viewer' as 'viewer' | 'operator',
  site_title: '',
  site_url: '',
  site_icp: '',
  site_description: '',
  site_copyright: '',
  download_base_url: '',
  ai_audit_enabled: false,
  ai_provider: 'openai' as 'openai' | 'anthropic',
  ai_base_url: '',
  ai_api_key: '',
  ai_model: '',
  ai_auto_apply: false,
  ai_auto_approve: true,
  ai_auto_approve_risk: 'low' as 'low' | 'medium' | 'high',
  ai_auto_reject: true,
  ai_auto_reject_risk: 'high' as 'low' | 'medium' | 'high',
  ai_temperature: '0.1',
  notify_email_enabled: false,
  smtp_host: '',
  smtp_port: '465',
  smtp_username: '',
  smtp_password: '',
  smtp_from_email: '',
  smtp_from_name: '',
  smtp_encryption: 'ssl' as 'ssl' | 'tls' | 'none',
  notify_webhook_enabled: false,
  notify_webhook_url: '',
  monitor_enabled: false,
  monitor_interval_minutes: 5,
  monitor_failure_threshold: 3,
  monitor_notify_enabled: true,
})

const descriptions: Record<string, string> = {
  register_mode: '关闭注册：不允许新用户注册；开放注册：任何人均可注册；邀请注册：必须凭邀请码注册',
  captcha_login: '开启后，登录时需输入图形验证码',
  captcha_register: '开启后，注册时需输入图形验证码',
  totp_login: '开启后，已绑定 2FA 的用户登录时需输入动态验证码',
  register_default_role: '新注册用户的初始角色（仅可选择 viewer/operator）',
  site_title: '网站名称，用于浏览器标题栏、导航栏等位置',
  site_url: '网站完整地址，如 https://example.com',
  site_icp: 'ICP 备案号，如 京ICP备xxxx号，可留空',
  site_description: '网站简介，用于 SEO 描述等，可留空',
  site_copyright: '底部版权信息，如 © 2026 XFrp，可留空',
  download_base_url: 'xfrps 发布包下载基础地址，用于公开安装脚本与安装页，如 https://domain/release',
  ai_audit_enabled: '开启后，社区节点审核界面可使用 AI 辅助审核（需配置 AI 服务）',
  ai_provider: 'AI 服务提供商，支持 OpenAI 与 Anthropic 两种调用格式',
  ai_base_url: 'AI API 基础地址。OpenAI 填到 /v1（如 https://api.openai.com/v1）；Anthropic 填域名（如 https://api.anthropic.com）',
  ai_api_key: 'AI API 密钥（加密存储，留空表示不修改）',
  ai_model: '模型名称，如 gpt-4o-mini、claude-3-5-sonnet-latest',
  ai_auto_apply: '开启后，AI 审核可自动应用结论（通过/拒绝直接改变节点状态）',
  ai_auto_approve: '允许 AI 自动通过审核',
  ai_auto_approve_risk: '自动通过的风险等级上限（低/中/高）',
  ai_auto_reject: '允许 AI 自动拒绝审核',
  ai_auto_reject_risk: '自动拒绝的风险等级下限（低/中/高）',
  ai_temperature: 'AI 模型温度（0~2，越小输出越稳定）',
  notify_email_enabled: '开启后，节点审核通过/拒绝会向提交者邮箱发送通知',
  smtp_host: 'SMTP 服务器地址，如 smtp.example.com',
  smtp_port: 'SMTP 端口（465/587/25）',
  smtp_username: 'SMTP 登录用户名',
  smtp_password: 'SMTP 登录密码（加密存储，留空表示不修改）',
  smtp_from_email: '发件人邮箱地址',
  smtp_from_name: '发件人显示名称',
  smtp_encryption: 'SMTP 加密方式：ssl(465)/tls(587)/none(25)',
  notify_webhook_enabled: '开启后，节点审核结果会 POST 到下方 Webhook 地址',
  notify_webhook_url: 'Webhook 通知地址（审核结果以 JSON 形式推送）',
  monitor_enabled: '开启后，定时巡检全部节点（需配置计划任务 php think xfrp:node-monitor）',
  monitor_interval_minutes: '巡检间隔（分钟）：距上次检测超过该时长的节点才会被检测',
  monitor_failure_threshold: '连续失败判定阈值：连续 N 次检测失败才标记离线（防瞬时抖动）',
  monitor_notify_enabled: '开启后，节点上下线状态变更会 POST 到上方 Webhook 地址',
}

// 加载设置
async function loadSettings() {
  loading.value = true
  try {
    const items = await listSettings()
    items.forEach((item) => {
      switch (item.key) {
        case 'register_mode':
          form.register_mode = item.value as RegisterMode
          break
        case 'captcha_login':
          form.captcha_login = item.value === '1'
          break
        case 'captcha_register':
          form.captcha_register = item.value === '1'
          break
        case 'totp_login':
          form.totp_login = item.value === '1'
          break
        case 'register_default_role':
          form.register_default_role = item.value as 'viewer' | 'operator'
          break
        case 'site_title':
          form.site_title = item.value
          break
        case 'site_url':
          form.site_url = item.value
          break
        case 'site_icp':
          form.site_icp = item.value
          break
        case 'site_description':
          form.site_description = item.value
          break
        case 'site_copyright':
          form.site_copyright = item.value
          break
        case 'download_base_url':
          form.download_base_url = item.value
          break
        case 'site_favicon':
          faviconUrl.value = item.value
          break
        case 'ai_audit_enabled':
          form.ai_audit_enabled = item.value === '1'
          break
        case 'ai_provider':
          form.ai_provider = item.value as 'openai' | 'anthropic'
          break
        case 'ai_base_url':
          form.ai_base_url = item.value
          break
        case 'ai_api_key':
          form.ai_api_key = ''
          hasAiApiKey.value = !!item.has_ai_api_key
          break
        case 'ai_model':
          form.ai_model = item.value
          break
        case 'ai_auto_apply':
          form.ai_auto_apply = item.value === '1'
          break
        case 'ai_auto_approve':
          form.ai_auto_approve = item.value === '1'
          break
        case 'ai_auto_approve_risk':
          form.ai_auto_approve_risk = item.value as 'low' | 'medium' | 'high'
          break
        case 'ai_auto_reject':
          form.ai_auto_reject = item.value === '1'
          break
        case 'ai_auto_reject_risk':
          form.ai_auto_reject_risk = item.value as 'low' | 'medium' | 'high'
          break
        case 'ai_temperature':
          form.ai_temperature = item.value
          break
        case 'notify_email_enabled':
          form.notify_email_enabled = item.value === '1'
          break
        case 'smtp_host':
          form.smtp_host = item.value
          break
        case 'smtp_port':
          form.smtp_port = item.value
          break
        case 'smtp_username':
          form.smtp_username = item.value
          break
        case 'smtp_password':
          form.smtp_password = ''
          hasSmtpPassword.value = !!item.has_smtp_password
          break
        case 'smtp_from_email':
          form.smtp_from_email = item.value
          break
        case 'smtp_from_name':
          form.smtp_from_name = item.value
          break
        case 'smtp_encryption':
          form.smtp_encryption = item.value as 'ssl' | 'tls' | 'none'
          break
        case 'notify_webhook_enabled':
          form.notify_webhook_enabled = item.value === '1'
          break
        case 'notify_webhook_url':
          form.notify_webhook_url = item.value
          break
        case 'monitor_enabled':
          form.monitor_enabled = item.value === '1'
          break
        case 'monitor_interval_minutes':
          form.monitor_interval_minutes = parseInt(item.value) || 5
          break
        case 'monitor_failure_threshold':
          form.monitor_failure_threshold = parseInt(item.value) || 3
          break
        case 'monitor_notify_enabled':
          form.monitor_notify_enabled = item.value === '1'
          break
      }
    })
  } catch (e: any) {
    ElMessage.error(e.message || '加载设置失败')
  } finally {
    loading.value = false
  }
}

// 保存
async function handleSave() {
  saving.value = true
  try {
    const payload: SettingUpdatePayload = {
      register_mode: form.register_mode,
      captcha_login: form.captcha_login ? '1' : '0',
      captcha_register: form.captcha_register ? '1' : '0',
      totp_login: form.totp_login ? '1' : '0',
      register_default_role: form.register_default_role,
      site_title: form.site_title,
      site_url: form.site_url,
      site_icp: form.site_icp,
      site_description: form.site_description,
      site_copyright: form.site_copyright,
      download_base_url: form.download_base_url,
      ai_audit_enabled: form.ai_audit_enabled ? '1' : '0',
      ai_provider: form.ai_provider,
      ai_base_url: form.ai_base_url,
      ai_model: form.ai_model,
      ai_auto_apply: form.ai_auto_apply ? '1' : '0',
      ai_auto_approve: form.ai_auto_approve ? '1' : '0',
      ai_auto_approve_risk: form.ai_auto_approve_risk,
      ai_auto_reject: form.ai_auto_reject ? '1' : '0',
      ai_auto_reject_risk: form.ai_auto_reject_risk,
      ai_temperature: form.ai_temperature,
      notify_email_enabled: form.notify_email_enabled ? '1' : '0',
      smtp_host: form.smtp_host,
      smtp_port: form.smtp_port,
      smtp_username: form.smtp_username,
      smtp_from_email: form.smtp_from_email,
      smtp_from_name: form.smtp_from_name,
      smtp_encryption: form.smtp_encryption,
      notify_webhook_enabled: form.notify_webhook_enabled ? '1' : '0',
      notify_webhook_url: form.notify_webhook_url,
      monitor_enabled: form.monitor_enabled ? '1' : '0',
      monitor_interval_minutes: String(form.monitor_interval_minutes),
      monitor_failure_threshold: String(form.monitor_failure_threshold),
      monitor_notify_enabled: form.monitor_notify_enabled ? '1' : '0',
    }
    // api_key / smtp_password 留空表示不修改
    if (form.ai_api_key) {
      payload.ai_api_key = form.ai_api_key
    }
    if (form.smtp_password) {
      payload.smtp_password = form.smtp_password
    }
    await updateSettings(payload)
    ElMessage.success('保存成功')
  } catch (e: any) {
    ElMessage.error(e.message || '保存失败')
  } finally {
    saving.value = false
  }
}

// 上传 favicon
async function handleFaviconUpload(options: any) {
  const file = options.file as File
  faviconUploading.value = true
  try {
    const result = await uploadFavicon(file)
    faviconUrl.value = result.url
    ElMessage.success('favicon 上传成功')
    options.onSuccess?.(result)
  } catch (e: any) {
    ElMessage.error(e.message || '上传失败')
    options.onError?.(e)
  } finally {
    faviconUploading.value = false
  }
}

// 移除 favicon
async function handleRemoveFavicon() {
  try {
    await removeFavicon()
    faviconUrl.value = ''
    ElMessage.success('已移除 favicon')
  } catch (e: any) {
    ElMessage.error(e.message || '移除失败')
  }
}

// 测试 AI 接口连接
async function handleAiTest() {
  aiTesting.value = true
  aiTestResult.value = null
  try {
    aiTestResult.value = await testAiConnection({
      ai_provider: form.ai_provider,
      ai_base_url: form.ai_base_url,
      ai_api_key: form.ai_api_key,
      ai_model: form.ai_model,
    })
    if (aiTestResult.value.ok) {
      ElMessage.success('AI 接口连接成功')
    } else {
      ElMessage.error('AI 接口连接失败')
    }
  } catch (e: any) {
    ElMessage.error(e.message || '测试失败')
  } finally {
    aiTesting.value = false
  }
}

onMounted(loadSettings)
</script>

<template>
  <div class="app-container" v-loading="loading">
    <el-card shadow="never" class="mb-16">
      <template #header>
        <div class="card-header">
          <span>系统设置</span>
          <el-button :icon="Refresh" link @click="loadSettings">刷新</el-button>
        </div>
      </template>

      <el-form :model="form" label-width="160px" label-position="right" style="max-width: 720px">
        <!-- 注册模式 -->
        <el-form-item label="注册模式">
          <el-radio-group v-model="form.register_mode">
            <el-radio value="closed">关闭注册</el-radio>
            <el-radio value="open">开放注册</el-radio>
            <el-radio value="invite">邀请注册</el-radio>
          </el-radio-group>
          <div class="form-tip">{{ descriptions.register_mode }}</div>
        </el-form-item>

        <!-- 新用户默认角色 -->
        <el-form-item v-if="form.register_mode !== 'closed'" label="新用户默认角色">
          <el-radio-group v-model="form.register_default_role">
            <el-radio value="viewer">只读（viewer）</el-radio>
            <el-radio value="operator">操作员（operator）</el-radio>
          </el-radio-group>
          <div class="form-tip">{{ descriptions.register_default_role }}</div>
        </el-form-item>

        <el-divider content-position="left">验证码</el-divider>

        <!-- 登录验证码 -->
        <el-form-item label="登录验证码">
          <el-switch v-model="form.captcha_login" />
          <div class="form-tip">{{ descriptions.captcha_login }}</div>
        </el-form-item>

        <!-- 注册验证码 -->
        <el-form-item label="注册验证码">
          <el-switch v-model="form.captcha_register" />
          <div class="form-tip">{{ descriptions.captcha_register }}</div>
        </el-form-item>

        <el-divider content-position="left">两步验证</el-divider>

        <!-- 登录 2FA -->
        <el-form-item label="登录 2FA（TOTP）">
          <el-switch v-model="form.totp_login" />
          <div class="form-tip">{{ descriptions.totp_login }}</div>
        </el-form-item>

        <el-divider content-position="left">网站信息</el-divider>

        <el-form-item label="网站标题">
          <el-input v-model="form.site_title" placeholder="请输入网站标题" maxlength="100" show-word-limit />
          <div class="form-tip">{{ descriptions.site_title }}</div>
        </el-form-item>

        <el-form-item label="网站地址">
          <el-input v-model="form.site_url" placeholder="如：https://example.com" maxlength="255" />
          <div class="form-tip">{{ descriptions.site_url }}</div>
        </el-form-item>

        <el-form-item label="备案号">
          <el-input v-model="form.site_icp" placeholder="如：京ICP备xxxx号（可留空）" maxlength="100" />
          <div class="form-tip">{{ descriptions.site_icp }}</div>
        </el-form-item>

        <el-form-item label="网站描述">
          <el-input
            v-model="form.site_description"
            type="textarea"
            :rows="3"
            placeholder="网站简介（可留空）"
            maxlength="500"
            show-word-limit
          />
          <div class="form-tip">{{ descriptions.site_description }}</div>
        </el-form-item>

        <el-form-item label="版权信息">
          <el-input v-model="form.site_copyright" placeholder="如：© 2026 XFrp（可留空）" maxlength="200" />
          <div class="form-tip">{{ descriptions.site_copyright }}</div>
        </el-form-item>

        <el-form-item label="网站图标（favicon）">
          <div class="favicon-setting">
            <div v-if="faviconUrl" class="favicon-setting__preview">
              <img :src="faviconUrl" alt="favicon" />
              <el-button type="danger" link @click="handleRemoveFavicon">移除</el-button>
            </div>
            <el-upload
              :show-file-list="false"
              accept=".png,.jpg,.jpeg,.webp"
              :http-request="handleFaviconUpload"
            >
              <el-button type="primary" :loading="faviconUploading">
                {{ faviconUrl ? '更换图标' : '上传图标' }}
              </el-button>
            </el-upload>
          </div>
          <div class="form-tip">支持 PNG、JPEG 和 WebP，最大 512 × 512，文件不超过 1 MB。</div>
        </el-form-item>

        <el-form-item label="下载基础地址">
          <el-input
            v-model="form.download_base_url"
            placeholder="如：https://domain/release（可留空）"
            maxlength="255"
          />
          <div class="form-tip">{{ descriptions.download_base_url }}</div>
        </el-form-item>

        <el-divider content-position="left">AI 审核</el-divider>

        <el-form-item label="开启 AI 审核">
          <el-switch v-model="form.ai_audit_enabled" />
          <div class="form-tip">{{ descriptions.ai_audit_enabled }}</div>
        </el-form-item>

        <el-form-item label="AI 服务提供商">
          <el-radio-group v-model="form.ai_provider">
            <el-radio value="openai">OpenAI</el-radio>
            <el-radio value="anthropic">Anthropic</el-radio>
          </el-radio-group>
          <div class="form-tip">{{ descriptions.ai_provider }}</div>
        </el-form-item>

        <el-form-item label="API 基础地址">
          <el-input
            v-model="form.ai_base_url"
            placeholder="如：https://api.openai.com/v1"
            maxlength="255"
          />
          <div class="form-tip">{{ descriptions.ai_base_url }}</div>
        </el-form-item>

        <el-form-item label="API 密钥">
          <el-input
            v-model="form.ai_api_key"
            type="password"
            show-password
            :placeholder="hasAiApiKey ? '已配置，留空表示不修改' : '请输入 API 密钥'"
            maxlength="255"
          />
          <div class="form-tip">{{ descriptions.ai_api_key }}</div>
        </el-form-item>

        <el-form-item label="模型名称">
          <el-input
            v-model="form.ai_model"
            placeholder="如：gpt-4o-mini、claude-3-5-sonnet-latest"
            maxlength="100"
          />
          <div class="form-tip">{{ descriptions.ai_model }}</div>
        </el-form-item>

        <el-form-item label="接口测试">
          <div class="ai-test">
            <el-button type="primary" plain :loading="aiTesting" @click="handleAiTest">
              {{ aiTesting ? '测试中…' : '测试 AI 连接' }}
            </el-button>
            <div
              v-if="aiTestResult"
              class="ai-test__result"
              :class="aiTestResult.ok ? 'is-ok' : 'is-error'"
            >
              <span v-if="aiTestResult.ok">
                连接成功，耗时 {{ aiTestResult.latency_ms }}ms
              </span>
              <span v-else>
                连接失败，耗时 {{ aiTestResult.latency_ms }}ms
              </span>
              <div v-if="aiTestResult.reply" class="ai-test__reply">
                回复：{{ aiTestResult.reply }}
              </div>
              <div v-if="aiTestResult.error" class="ai-test__reply">
                错误：{{ aiTestResult.error }}
              </div>
            </div>
          </div>
          <div class="form-tip">
            使用当前填写的配置发起一次真实请求，用于验证 API 地址、密钥与模型是否正确。
          </div>
        </el-form-item>

        <el-divider content-position="left">AI 自动审核策略</el-divider>

        <el-form-item label="自动应用结论">
          <el-switch v-model="form.ai_auto_apply" />
          <div class="form-tip">{{ descriptions.ai_auto_apply }}</div>
        </el-form-item>

        <el-form-item label="自动通过">
          <el-switch v-model="form.ai_auto_approve" :disabled="!form.ai_auto_apply" />
          <div class="form-tip">{{ descriptions.ai_auto_approve }}</div>
        </el-form-item>

        <el-form-item v-if="form.ai_auto_apply" label="通过风险上限">
          <el-select v-model="form.ai_auto_approve_risk" style="width: 260px">
            <el-option label="低风险（仅低风险自动通过）" value="low" />
            <el-option label="中风险（低/中风险自动通过）" value="medium" />
            <el-option label="高风险（全部自动通过）" value="high" />
          </el-select>
          <div class="form-tip">{{ descriptions.ai_auto_approve_risk }}</div>
        </el-form-item>

        <el-form-item label="自动拒绝">
          <el-switch v-model="form.ai_auto_reject" :disabled="!form.ai_auto_apply" />
          <div class="form-tip">{{ descriptions.ai_auto_reject }}</div>
        </el-form-item>

        <el-form-item v-if="form.ai_auto_apply" label="拒绝风险下限">
          <el-select v-model="form.ai_auto_reject_risk" style="width: 260px">
            <el-option label="低风险（低/中/高均自动拒绝）" value="low" />
            <el-option label="中风险（中/高风险自动拒绝）" value="medium" />
            <el-option label="高风险（仅高风险自动拒绝）" value="high" />
          </el-select>
          <div class="form-tip">{{ descriptions.ai_auto_reject_risk }}</div>
        </el-form-item>

        <el-form-item label="模型温度">
          <el-input v-model="form.ai_temperature" placeholder="0.1" style="width: 160px" />
          <div class="form-tip">{{ descriptions.ai_temperature }}</div>
        </el-form-item>

        <el-divider content-position="left">审核通知</el-divider>

        <el-form-item label="邮件通知">
          <el-switch v-model="form.notify_email_enabled" />
          <div class="form-tip">{{ descriptions.notify_email_enabled }}</div>
        </el-form-item>

        <template v-if="form.notify_email_enabled">
          <el-form-item label="SMTP 服务器">
            <el-input v-model="form.smtp_host" placeholder="如：smtp.example.com" maxlength="255" />
            <div class="form-tip">{{ descriptions.smtp_host }}</div>
          </el-form-item>

          <el-form-item label="SMTP 端口">
            <el-input v-model="form.smtp_port" placeholder="465" maxlength="5" style="width: 160px" />
            <div class="form-tip">{{ descriptions.smtp_port }}</div>
          </el-form-item>

          <el-form-item label="加密方式">
            <el-select v-model="form.smtp_encryption" style="width: 200px">
              <el-option label="SSL（465）" value="ssl" />
              <el-option label="TLS（587）" value="tls" />
              <el-option label="无加密（25）" value="none" />
            </el-select>
            <div class="form-tip">{{ descriptions.smtp_encryption }}</div>
          </el-form-item>

          <el-form-item label="用户名">
            <el-input v-model="form.smtp_username" placeholder="SMTP 登录用户名" maxlength="255" />
            <div class="form-tip">{{ descriptions.smtp_username }}</div>
          </el-form-item>

          <el-form-item label="密码">
            <el-input
              v-model="form.smtp_password"
              type="password"
              show-password
              :placeholder="hasSmtpPassword ? '已配置，留空表示不修改' : '请输入 SMTP 密码'"
              maxlength="255"
            />
            <div class="form-tip">{{ descriptions.smtp_password }}</div>
          </el-form-item>

          <el-form-item label="发件人邮箱">
            <el-input v-model="form.smtp_from_email" placeholder="如：noreply@example.com" maxlength="255" />
            <div class="form-tip">{{ descriptions.smtp_from_email }}</div>
          </el-form-item>

          <el-form-item label="发件人名称">
            <el-input v-model="form.smtp_from_name" placeholder="如：XFrp 节点目录" maxlength="100" />
            <div class="form-tip">{{ descriptions.smtp_from_name }}</div>
          </el-form-item>
        </template>

        <el-form-item label="Webhook 通知">
          <el-switch v-model="form.notify_webhook_enabled" />
          <div class="form-tip">{{ descriptions.notify_webhook_enabled }}</div>
        </el-form-item>

        <el-form-item v-if="form.notify_webhook_enabled" label="Webhook 地址">
          <el-input v-model="form.notify_webhook_url" placeholder="如：https://example.com/hook" maxlength="255" />
          <div class="form-tip">{{ descriptions.notify_webhook_url }}</div>
        </el-form-item>

        <el-divider content-position="left">节点可用性监控</el-divider>

        <el-form-item label="启用监控">
          <el-switch v-model="form.monitor_enabled" />
          <div class="form-tip">{{ descriptions.monitor_enabled }}</div>
        </el-form-item>

        <template v-if="form.monitor_enabled">
          <el-form-item label="巡检间隔（分钟）">
            <el-input-number v-model="form.monitor_interval_minutes" :min="1" :max="1440" style="width: 200px" />
            <div class="form-tip">{{ descriptions.monitor_interval_minutes }}</div>
          </el-form-item>

          <el-form-item label="失败判定阈值（次）">
            <el-input-number v-model="form.monitor_failure_threshold" :min="1" :max="10" style="width: 200px" />
            <div class="form-tip">{{ descriptions.monitor_failure_threshold }}</div>
          </el-form-item>

          <el-form-item label="上下线告警">
            <el-switch v-model="form.monitor_notify_enabled" />
            <div class="form-tip">{{ descriptions.monitor_notify_enabled }}</div>
          </el-form-item>
        </template>

        <el-form-item>
          <el-button type="primary" :loading="saving" @click="handleSave">保 存</el-button>
          <el-button @click="loadSettings">重 置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-card shadow="never">
      <template #header>说明</template>
      <ul class="tips-list">
        <li><strong>关闭注册</strong>：仅管理员可在后台手动创建账号。</li>
        <li><strong>开放注册</strong>：任何访问登录页的用户均可自助注册，注册后获得设定的默认角色。</li>
        <li><strong>邀请注册</strong>：管理员在"邀请码管理"批量生成邀请码，新用户凭邀请码注册，邀请码使用后作废。</li>
        <li><strong>验证码</strong>：建议在公网部署时开启，可缓解暴力破解与批量注册。</li>
        <li><strong>2FA</strong>：开启后用户需在"个人中心-两步验证"主动绑定，绑定后登录需输入动态验证码。请提醒用户妥善保管验证器。</li>
        <li>所有设置修改即时生效，无需重启服务。</li>
      </ul>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.card-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-weight: 600;
}

.form-tip {
  font-size: 12px;
  color: #909399;
  line-height: 1.6;
  margin-top: 4px;
}

.ai-test {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  flex-wrap: wrap;

  &__result {
    font-size: 13px;
    line-height: 1.7;
    padding: 8px 12px;
    border-radius: 4px;
    max-width: 520px;

    &.is-ok {
      color: #67c23a;
      background: #f0f9eb;
      border: 1px solid #e1f3d8;
    }

    &.is-error {
      color: #f56c6c;
      background: #fef0f0;
      border: 1px solid #fde2e2;
    }
  }

  &__reply {
    margin-top: 4px;
    color: #606266;
    word-break: break-all;
  }
}

.favicon-setting {
  display: flex;
  align-items: center;
  gap: 16px;

  &__preview {
    display: flex;
    align-items: center;
    gap: 8px;

    img {
      width: 32px;
      height: 32px;
      object-fit: contain;
      border: 1px solid #e4e7ed;
      border-radius: 4px;
      padding: 2px;
      background: #fff;
    }
  }
}

.tips-list {
  margin: 0;
  padding-left: 20px;
  line-height: 1.8;
  color: #606266;
  font-size: 13px;

  li {
    margin-bottom: 4px;
  }

  strong {
    color: #303133;
  }
}
</style>
