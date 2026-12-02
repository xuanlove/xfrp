<script setup lang="ts">
// XFrp 一键配置页面
// 从 XFrp 管理后台拉取节点 common 段配置，预览后一键合并到当前 frpc
import { reactive, ref, computed } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Download, Check, Refresh } from '@element-plus/icons-vue'
import {
  fetchQuickConfig,
  applyQuickConfig,
  type QuickConfigFetchResp,
} from '../api/frpc'

// 表单
const form = reactive({
  api_base_url: '',
  node_id: 1,
  node_token: '',
  include_token: true,
})

const fetching = ref(false)
const applying = ref(false)
const localCA = ref('')
const tlsServerName = ref('')
const fetchedConfig = ref<QuickConfigFetchResp | null>(null)

const applyConfig = computed(() => {
  const config = fetchedConfig.value?.config_json
  if (!config || (!localCA.value.trim() && !tlsServerName.value.trim())) return config
  const tls = { ...config.transport?.tls }
  if (localCA.value.trim()) tls.trustedCaFile = localCA.value.trim()
  if (tlsServerName.value.trim()) tls.serverName = tlsServerName.value.trim()
  return { ...config, transport: { ...config.transport, tls } }
})

const configPreview = computed(() => JSON.stringify(applyConfig.value ?? {}, null, 2))

// 预览的 TOML 文本
const tomlPreview = computed(() => {
  if (!fetchedConfig.value) return ''
  return fetchedConfig.value.content
})

// 拉取配置
async function handleFetch() {
  if (!form.api_base_url) {
    ElMessage.warning('请输入 XFrp 管理 API 地址')
    return
  }
  if (!form.node_id || form.node_id <= 0) {
    ElMessage.warning('请输入有效的节点 ID')
    return
  }

  fetching.value = true
  fetchedConfig.value = null
  try {
    const resp = await fetchQuickConfig({
      api_base_url: form.api_base_url,
      node_id: form.node_id,
      node_token: form.node_token || undefined,
      include_token: form.include_token,
    })
    fetchedConfig.value = resp
    ElMessage.success(`已获取节点 #${resp.node.id} ${resp.node.name} 的配置`)
  } catch (e: any) {
    ElMessage.error(e.message || '拉取配置失败')
  } finally {
    fetching.value = false
  }
}

// 应用配置（仅合并 common 段）
async function handleApply() {
  if (!applyConfig.value) {
    ElMessage.warning('请先拉取配置')
    return
  }

  try {
    await ElMessageBox.confirm(
      '将合并 common 段配置到当前 frpc，保留现有的 proxies 和 visitors。确认继续？',
      '一键配置确认',
      { type: 'warning' },
    )
  } catch {
    return
  }

  applying.value = true
  try {
    const resp = await applyQuickConfig({
      config_json: applyConfig.value,
    })
    if (resp.applied) {
      ElMessage.success('已连接到目标节点。新配置仅在当前进程内生效。')
      fetchedConfig.value = null
    } else {
      ElMessage.warning('配置应用完成，但存在警告')
    }
  } catch (e: any) {
    ElMessage.error(e.message || '应用配置失败')
  } finally {
    applying.value = false
  }
}

// 重置
function handleReset() {
  fetchedConfig.value = null
  form.api_base_url = ''
  form.node_id = 1
  form.node_token = ''
  form.include_token = true
  localCA.value = ''
  tlsServerName.value = ''
}
</script>

<template>
  <div class="quick-config-page">
    <!-- 标题区 -->
    <div class="page-header">
      <div>
        <h1 class="page-title">XFrp 一键配置</h1>
        <p class="page-subtitle">
          从 XFrp 管理后台拉取节点配置，一键合并 common 段到当前 frpc
        </p>
      </div>
    </div>

    <!-- 输入表单 -->
    <el-card shadow="never" class="form-card">
      <template #header>
        <span>节点信息</span>
      </template>
      <el-form :model="form" label-width="200px" style="max-width: 640px">
        <el-form-item label="XFrp 管理 API 地址" required>
          <el-input
            v-model="form.api_base_url"
            placeholder="如：http://127.0.0.1:8765/api"
          />
        </el-form-item>
        <el-form-item label="节点 ID" required>
          <el-input-number v-model="form.node_id" :min="1" />
        </el-form-item>
        <el-form-item label="Node Token">
          <el-input
            v-model="form.node_token"
            type="password"
            show-password
            placeholder="私有节点需要填写，官方/公共节点可留空"
          />
        </el-form-item>
        <el-form-item label="包含真实 Token">
          <el-switch v-model="form.include_token" />
          <span class="form-hint">
            开启后拉取的配置中将包含 auth.token（需提供有效 Node Token）
          </span>
        </el-form-item>
        <el-form-item>
          <el-button
            type="primary"
            :icon="Download"
            :loading="fetching"
            @click="handleFetch"
          >
            拉取配置
          </el-button>
          <el-button :icon="Refresh" @click="handleReset">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <!-- 预览与应用 -->
    <el-card v-if="fetchedConfig" shadow="never" class="preview-card">
      <template #header>
        <div class="preview-header">
          <span>配置预览</span>
          <div class="preview-actions">
            <el-tag type="info">
              节点 #{{ fetchedConfig.node.id }} {{ fetchedConfig.node.name }}
            </el-tag>
            <el-tag>{{ fetchedConfig.node.tag }}</el-tag>
            <el-tag v-if="fetchedConfig.node.region" type="success">
              {{ fetchedConfig.node.region }}
            </el-tag>
          </div>
        </div>
      </template>

      <el-form label-width="160px">
        <el-form-item label="私有 CA 文件">
          <el-input v-model="localCA" placeholder="frpc 所在机器上的 CA PEM 路径" />
        </el-form-item>
        <el-form-item label="TLS 服务器名称">
          <el-input v-model="tlsServerName" placeholder="默认使用节点地址" />
        </el-form-item>
      </el-form>

      <el-tabs>
        <el-tab-pane label="JSON">
          <pre class="config-preview">{{ configPreview }}</pre>
        </el-tab-pane>
        <el-tab-pane label="节点下发的 TOML">
          <pre class="config-preview">{{ tomlPreview }}</pre>
        </el-tab-pane>
      </el-tabs>

      <div class="apply-section">
        <el-alert
          title="合并策略：仅合并 common 段"
          type="info"
          :closable="false"
          show-icon
        >
          应用后，frpc 的 serverAddr/serverPort/auth/transport 等 common 段字段
          将被替换为节点配置，现有的 proxies 和 visitors 配置将被保留。
        </el-alert>
        <el-button
          type="success"
          :icon="Check"
          :loading="applying"
          size="large"
          @click="handleApply"
        >
          一键应用配置
        </el-button>
      </div>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.quick-config-page {
  padding: $spacing-xl;
  overflow-y: auto;
  height: 100%;
}

.page-header {
  margin-bottom: $spacing-xl;
}

.form-card {
  margin-bottom: $spacing-xl;
}

.form-hint {
  margin-left: $spacing-md;
  color: $color-text-muted;
  font-size: $font-size-sm;
}

.preview-card {
  margin-bottom: $spacing-xl;
}

.preview-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.preview-actions {
  display: flex;
  gap: $spacing-sm;
}

.config-preview {
  background: $color-bg-tertiary;
  padding: $spacing-lg;
  border-radius: $radius-md;
  font-family: 'Consolas', 'Monaco', monospace;
  font-size: 13px;
  line-height: 1.6;
  overflow-x: auto;
  white-space: pre-wrap;
  word-break: break-all;
  margin: 0;
  max-height: 400px;
  overflow-y: auto;
}

.apply-section {
  margin-top: $spacing-lg;
  display: flex;
  flex-direction: column;
  gap: $spacing-md;
  align-items: flex-start;
}
</style>
