<script setup lang="ts">
// XFrp 一键配置页面
// 仅试连连接参数，用户单独确认后再写入配置文件
import { reactive, ref, computed, onMounted, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { Download, Check, Refresh } from '@element-plus/icons-vue'
import {
  fetchQuickConfig,
  applyQuickConfig,
  getQuickState,
  confirmQuick,
  type QuickState,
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

const state = ref<QuickState>()
const busy = ref(false)
const notice = ref('')
const failed = ref(false)
const locked = computed(() => fetching.value || applying.value || busy.value)
const preview = computed(() => {
  const config = applyConfig.value
  if (!config) return ''
  const tls = config.transport?.tls
  return JSON.stringify({
    serverAddr: config.serverAddr,
    serverPort: config.serverPort,
    auth: { method: config.auth?.method, token: config.auth?.token ? '已隐藏' : '未提供' },
    transport: { protocol: config.transport?.protocol, tcpMux: config.transport?.tcpMux,
      tls: { enable: tls?.enable, serverName: tls?.serverName, trustedCaFile: tls?.trustedCaFile } },
  }, null, 2)
})
const changes = computed(() => {
  const fields = new Set(fetchedConfig.value?.changes || [])
  if (localCA.value.trim()) fields.add('transport.tls.trustedCaFile')
  if (tlsServerName.value.trim()) fields.add('transport.tls.serverName')
  return [...fields].join('、')
})
let revision = 0
async function refresh() {
  const id = ++revision
  try {
    const value = await getQuickState()
    if (revision === id) state.value = value
  } catch {
    if (revision === id) state.value = undefined
  }
}
onMounted(refresh)
watch(form, () => {
  fetchedConfig.value = null
  localCA.value = ''
  tlsServerName.value = ''
})
function refreshStatus() {
  notice.value = ''
  return refresh()
}
async function persist(restore: boolean) {
  const current = state.value
  const id = restore ? current?.restore : current?.trial
  if (!current || !id || locked.value) return
  busy.value = true
  try {
    await ElMessageBox.confirm(
      restore
        ? `将用备份恢复 ${current.file}，重启客户端后生效。当前连接保持不变。`
        : `将 ${current.address}:${current.port} 保存至 ${current.file}，更新 ${current.changes?.join('、')}。仅保留上一次备份。`,
      restore ? '恢复上次备份' : '保存试连配置',
      { type: 'warning', confirmButtonText: restore ? '确认恢复' : '确认保存', cancelButtonText: '取消' },
    )
  } catch {
    busy.value = false
    return
  }
  ++revision
  try {
    state.value = await confirmQuick(id, restore)
    failed.value = false
    notice.value = restore ? '已恢复原文件。当前连接不变，重启后使用原配置。' : '保存成功，重启后继续使用此节点。'
  } catch (e: any) {
    failed.value = true
    notice.value = (e.message || '操作失败') + '。当前连接不变，重启前请核对磁盘配置。'
    await refresh()
  } finally {
    busy.value = false
  }
}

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

// 仅试连，不写入文件
async function handleApply() {
  if (!applyConfig.value) {
    ElMessage.warning('请先拉取配置')
    return
  }

  try {
    await ElMessageBox.confirm(
      '仅本次连接。试连成功后切换到目标节点，保留现有代理和访问者。未保存时，重启会读取原文件。',
      '一键配置确认',
      { type: 'warning' },
    )
  } catch {
    return
  }

  applying.value = true
  ++revision
  try {
    const resp = await applyQuickConfig({
      config_json: applyConfig.value,
    })
    if (resp.applied) {
      state.value = resp.state
      failed.value = false
      notice.value = '试连成功，未修改本地配置文件。'
      ElMessage.success('已连接到目标节点。新配置仅在当前进程内生效。')
      fetchedConfig.value = null
    } else {
      ElMessage.warning('配置应用完成，但存在警告')
    }
  } catch (e: any) {
    failed.value = true
    notice.value = e.message || '试连失败'
    await refresh()
    ElMessage.error(notice.value)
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
          先试连，再决定是否保留。管理面板、代理和访问者配置保持不变。
        </p>
      </div>
    </div>

    <el-card shadow="never" class="form-card quick-status">
      <template #header>
        <div class="preview-header"><span>连接与保存状态</span>
          <el-button link :disabled="locked" @click="refreshStatus">刷新状态</el-button>
        </div>
      </template>
      <el-alert v-if="notice" :title="notice" :type="failed ? 'error' : 'success'" :closable="false" />
      <template v-if="state">
        <p>当前连接　<el-tag :type="state.connected ? 'success' : 'warning'">{{ state.connected ? '已连接' : '未连接' }}</el-tag>　{{ state.address }}:{{ state.port }}</p>
        <p>重启配置　{{ state.disk === 'saved' ? '连接参数与磁盘一致' : state.disk === 'different' ? '与当前连接不同，重启后读取磁盘配置' : '无法确认，请核对启动配置' }}</p>
        <p v-if="state.file">目标文件　<code>{{ state.file }}</code></p>
        <p v-if="state.changes?.length">与磁盘不同的字段　{{ state.changes.join('、') }}</p>
        <p v-if="state.backup">上次备份　<code>{{ state.backup }}</code></p>
        <el-alert v-if="state.reason" :title="state.reason" type="warning" :closable="false" />
        <div class="persist-actions">
          <el-button type="primary" :disabled="!state.trial || locked" @click="persist(false)">保存，重启后继续使用</el-button>
          <el-button v-if="state.restore" :disabled="locked" @click="persist(true)">恢复上次备份</el-button>
        </div>
      </template>
      <p v-else>尚未获取状态，请刷新后重试。</p>
    </el-card>
    <!-- 输入表单 -->
    <el-card shadow="never" class="form-card">
      <template #header>
        <span>节点信息</span>
      </template>
      <el-form :disabled="locked" :model="form" label-width="200px" style="max-width: 640px">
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

      <el-form :disabled="locked" label-width="160px">
        <el-form-item label="私有 CA 文件">
          <el-input v-model="localCA" placeholder="frpc 所在机器上的 CA PEM 路径" />
        </el-form-item>
        <el-form-item label="TLS 服务器名称">
          <el-input v-model="tlsServerName" placeholder="默认使用节点地址" />
        </el-form-item>
      </el-form>

      <p>目标节点　{{ applyConfig?.serverAddr }}:{{ applyConfig?.serverPort }}　TLS {{ applyConfig?.transport?.tls?.enable ? '已启用' : '请核对' }}</p>
      <p>预计变更　{{ changes || '未发现差异或凭据不完整' }}</p>
      <pre class="config-preview">{{ preview }}</pre>

      <div class="apply-section">
        <el-alert
          title="仅本次连接"
          type="info"
          :closable="false"
          show-icon
        >
          试连不会改写配置。保存前请核对目标节点和变更字段。
        </el-alert>
        <el-button
          type="success"
          :icon="Check"
          :loading="applying"
          :disabled="locked"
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

.quick-status {
  overflow-wrap: anywhere;
}
.persist-actions {
  display: flex;
  flex-wrap: wrap;
  gap: $spacing-sm;
  margin-top: $spacing-md;
  .el-button { margin: 0; }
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
