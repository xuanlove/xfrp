<script setup lang="ts">
// 公共节点配置编辑（结构化表单，与自营节点 NodeConfigEdit 对齐）
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowLeft, View, Refresh, Check } from '@element-plus/icons-vue'
import * as TOML from '@iarna/toml'
import ConfigDeploymentStatus from '@/components/ConfigDeploymentStatus.vue'
import { HttpError } from '@/api/http'
import {
  getPublicNodeConfig,
  updatePublicNodeConfig,
  validatePublicNodeConfig,
  reloadPublicNodeConfig,
} from '@/api/publicNode'
import type { NodeConfig } from '@/types'
import { changedNodeConfig, copyNodeConfig, nodeConfigForm, rebaseNodeConfig, snapshotNodeConfig } from '@/utils/nodeConfig'

const route = useRoute()
const router = useRouter()
const nodeId = computed(() => Number(route.params.id))

const loading = ref(false)
const submitting = ref(false)
const configLoaded = ref(false)
const statusRefresh = ref(0)
let baseVersion = 0
let baseline: NodeConfig = {}
// 是否可编辑/下发（后端按节点归属校验；无权限时加载失败，保持 false）
const canEdit = ref(false)

// 表单数据（字段名与 Go 端 v1.ServerConfig JSON tag 一致，使用 camelCase）
const form = reactive<NodeConfig & { allowPorts: string }>({
  auth: {
    method: 'token',
    token: '',
    additionalScopes: [],
  },
  log: {
    to: 'console',
    level: 'info',
    maxDays: 3,
    disablePrintColor: false,
  },
  transport: {
    tcpMux: true,
    tcpMuxKeepaliveInterval: 60,
    tcpKeepalive: 7200,
    maxPoolCount: 5,
    heartbeatTimeout: 90,
    quic: {
      keepalivePeriod: 10,
      maxIdleTimeout: 30,
      maxIncomingStreams: 100000,
    },
    tls: {
      force: false,
      certFile: '',
      keyFile: '',
      trustedCaFile: '',
    },
  },
  webServer: {
    addr: '',
    port: 7500,
    user: '',
    password: '',
    assetsDir: '',
    pprofEnable: false,
  },
  maxPortsPerClient: 0,
  userConnTimeout: 10,
  udpPacketSize: 1500,
  natholeAnalysisDataReserveHours: 168,
  allowPorts: '',
  custom404Page: '',
  enablePrometheus: false,
  vhostHTTPTimeout: 60,
  // vhost HTTP/HTTPS 监听端口（0=禁用/未提供，修改后需重启 frps 生效）
  vhostHTTPPort: 0,
  vhostHTTPSPort: 0,
  subDomainHost: '',
  detailedErrorsToClient: true,
  sshTunnelGateway: {
    bindPort: 0,
    privateKeyFile: '',
    autoGenPrivateKeyPath: '',
    authorizedKeysFile: '',
  },
})

const defaults = copyNodeConfig(form)

// 只读白名单字段（不在表单中展示编辑）
const readOnlyFields = reactive<Record<string, any>>({})

// auth additionalScopes 选项
const scopeOptions = [
  { label: 'HeartBeats', value: 'HeartBeats' },
  { label: 'NewWorkConns', value: 'NewWorkConns' },
]

// 当前激活的折叠面板
const activeNames = ref(['auth', 'log', 'transport', 'webServer', 'advanced', 'sshTunnelGateway'])

// TOML 预览抽屉
const tomlDrawerVisible = ref(false)

// 生成 TOML 字符串
const tomlPreview = computed(() => {
  try {
    // 合并只读字段（allowPorts 会写为 TOML 数组）
    const fullConfig: any = { ...snapshotNodeConfig(form), ...readOnlyFields }
    return TOML.stringify(fullConfig)
  } catch (e: any) {
    return `# TOML 序列化失败: ${e.message}`
  }
})

// 加载配置
async function loadConfig(preserveDraft = false) {
  loading.value = true
  try {
    const resp = await getPublicNodeConfig(nodeId.value)
    const cfg = resp.config
    const current = nodeConfigForm(defaults, cfg)
    if (preserveDraft) {
      const revision = rebaseNodeConfig(baseline, form, current)
      if (resp.config_version === baseVersion && revision.serverFields.length === 0) {
        ElMessage.info('配置基线未变化')
        return
      }

      const messages = [`平台当前版本 v${resp.config_version}。待下发的修改会保留。`]
      if (revision.serverFields.length) {
        messages.push(`平台改动字段：${revision.serverFields.join('、')}。`)
      }
      if (revision.overlappingFields.length) {
        messages.push(`以下字段两边均有改动，更新基线后将保留你的输入：${revision.overlappingFields.join('、')}。`)
      }
      try {
        await ElMessageBox.confirm(messages.join(' '), '更新配置基线', {
          type: 'warning',
          confirmButtonText: '更新基线',
          cancelButtonText: '继续编辑',
        })
      } catch {
        return
      }
      Object.assign(form, revision.form)
    } else {
      Object.assign(form, current)
    }
    // 只读字段
    readOnlyFields.bindAddr = cfg.bindAddr
    readOnlyFields.bindPort = cfg.bindPort
    readOnlyFields.kcpBindPort = cfg.kcpBindPort
    readOnlyFields.quicBindPort = cfg.quicBindPort
    readOnlyFields.tcpmuxHTTPConnectPort = cfg.tcpmuxHTTPConnectPort
    readOnlyFields.proxyBindAddr = cfg.proxyBindAddr
    baseVersion = resp.config_version
    baseline = copyNodeConfig(current)
    configLoaded.value = true
    canEdit.value = true
  } catch (e: any) {
    canEdit.value = false
    ElMessage.error(e.message || '加载配置失败')
  } finally {
    loading.value = false
  }
}

// 保存并下发
async function handleSave() {
  if (!configLoaded.value) return
  try {
    await ElMessageBox.confirm(
      '保存后将立即下发配置到节点，确认继续？',
      '配置下发确认',
      { type: 'warning' }
    )
  } catch {
    return
  }
  submitting.value = true
  try {
    const submitted = copyNodeConfig(form)
    const payload = snapshotNodeConfig(changedNodeConfig(baseline, submitted))
    if (!Object.keys(payload).length) {
      ElMessage.info('没有待下发的修改')
      return
    }
    const resp = await updatePublicNodeConfig(nodeId.value, payload, baseVersion)
    baseVersion = resp.config_version
    baseline = submitted
    if (resp.restart_triggered) {
      ElMessage.info(`配置已保存（v${resp.config_version}），等待节点重启确认`)
    } else if (resp.restart_error) {
      ElMessage.warning(`配置已保存（v${resp.config_version}），重启请求未确认：${resp.restart_error}`)
    } else if (resp.apply_status === 'pending') {
      ElMessage.info(`配置已保存（v${resp.config_version}），等待节点确认生效`)
    } else {
      ElMessage.success(`配置已下发，新版本 v${resp.config_version}`)
    }
  } catch (e: any) {
    if (e instanceof HttpError && e.status === 409) {
      ElMessage.warning(e.message)
      await loadConfig(true)
    } else {
      ElMessage.error(e.message || '保存失败')
    }
  } finally {
    submitting.value = false
    statusRefresh.value++
  }
}

// 校验配置
async function handleValidate() {
  if (!configLoaded.value) return
  try {
    const payload = snapshotNodeConfig(changedNodeConfig(baseline, form))
    if (!Object.keys(payload).length) {
      ElMessage.info('没有待校验的修改')
      return
    }
    const resp = await validatePublicNodeConfig(nodeId.value, payload)
    if (resp.valid) {
      ElMessage.success('配置校验通过')
    } else {
      ElMessage.error(`校验失败：${resp.errors?.join('; ') || '未知错误'}`)
    }
  } catch (e: any) {
    ElMessage.error(e.message || '校验失败')
  }
}

// 强制 reload
async function handleReload() {
  try {
    await ElMessageBox.confirm(
      '重新读取节点磁盘上的配置并应用可热更新的字段？',
      '危险操作',
      { type: 'warning' }
    )
  } catch {
    return
  }
  try {
    await reloadPublicNodeConfig(nodeId.value)
    ElMessage.success('Reload 已触发')
  } catch (e: any) {
    ElMessage.error(e.message || 'Reload 失败')
  }
}

// 显示 TOML 预览
function showTomlPreview() {
  tomlDrawerVisible.value = true
}

onMounted(() => loadConfig())
</script>

<template>
  <div class="app-container" v-loading="loading">
    <!-- 顶部 -->
    <div class="mb-16 config-header">
      <el-button :icon="ArrowLeft" @click="router.back()">返回</el-button>
      <span class="page-title">公共节点配置编辑</span>
      <div class="flex-grow" />
      <el-button :icon="View" @click="showTomlPreview">TOML 预览</el-button>
      <el-button v-if="canEdit" :icon="Check" @click="handleValidate">校验配置</el-button>
      <el-button v-if="canEdit" :icon="Refresh" @click="handleReload">强制 reload</el-button>
      <el-button v-if="canEdit" type="primary" :loading="submitting" @click="handleSave">
        保存并下发
      </el-button>
    </div>

    <!-- 只读字段展示 -->
    <ConfigDeploymentStatus v-if="configLoaded" :node-id="nodeId" :refresh-key="statusRefresh" can-refresh-config @refresh-config="loadConfig(true)" public-node />

    <el-card shadow="never" class="mb-16" v-if="Object.keys(readOnlyFields).length">
      <template #header>
        <span>只读字段（受白名单保护，不可通过 API 修改）</span>
      </template>
      <el-descriptions :column="3" border size="small">
        <el-descriptions-item label="bindAddr">
          {{ readOnlyFields.bindAddr ?? '-' }}
        </el-descriptions-item>
        <el-descriptions-item label="bindPort">
          {{ readOnlyFields.bindPort ?? '-' }}
        </el-descriptions-item>
        <el-descriptions-item label="kcpBindPort">
          {{ readOnlyFields.kcpBindPort ?? '-' }}
        </el-descriptions-item>
        <el-descriptions-item label="quicBindPort">
          {{ readOnlyFields.quicBindPort ?? '-' }}
        </el-descriptions-item>
        <el-descriptions-item label="tcpmuxHTTPConnectPort">
          {{ readOnlyFields.tcpmuxHTTPConnectPort ?? '-' }}
        </el-descriptions-item>
        <el-descriptions-item label="proxyBindAddr">
          {{ readOnlyFields.proxyBindAddr ?? '-' }}
        </el-descriptions-item>
      </el-descriptions>
    </el-card>

    <!-- 结构化表单 -->
    <el-card shadow="never">
      <el-collapse v-model="activeNames">
        <!-- 认证 -->
        <el-collapse-item title="认证 (auth)" name="auth">
          <el-form label-width="220px" style="max-width: 720px">
            <el-form-item label="认证方式 method">
              <el-select v-model="form.auth!.method" style="width: 200px">
                <el-option label="token" value="token" />
                <el-option label="oidc" value="oidc" />
              </el-select>
            </el-form-item>
            <el-form-item label="token">
              <el-input
                v-model="form.auth!.token"
                placeholder="认证 token"
                show-password
              />
            </el-form-item>
            <el-form-item label="additionalScopes">
              <el-select
                v-model="form.auth!.additionalScopes"
                multiple
                style="width: 100%"
                placeholder="附加 scopes"
              >
                <el-option
                  v-for="o in scopeOptions"
                  :key="o.value"
                  :label="o.label"
                  :value="o.value"
                />
              </el-select>
            </el-form-item>
          </el-form>
        </el-collapse-item>

        <!-- 日志 -->
        <el-collapse-item title="日志 (log)" name="log">
          <el-form label-width="220px" style="max-width: 720px">
            <el-form-item label="输出位置 to">
              <el-select v-model="form.log!.to" style="width: 200px">
                <el-option label="console" value="console" />
                <el-option label="file" value="file" />
              </el-select>
            </el-form-item>
            <el-form-item label="日志级别 level">
              <el-select v-model="form.log!.level" style="width: 200px">
                <el-option label="trace" value="trace" />
                <el-option label="debug" value="debug" />
                <el-option label="info" value="info" />
                <el-option label="warn" value="warn" />
                <el-option label="error" value="error" />
              </el-select>
            </el-form-item>
            <el-form-item label="最大保留天数 maxDays">
              <el-input-number v-model="form.log!.maxDays" :min="0" />
            </el-form-item>
            <el-form-item label="禁用彩色输出 disablePrintColor">
              <el-switch v-model="form.log!.disablePrintColor" />
            </el-form-item>
          </el-form>
        </el-collapse-item>

        <!-- 传输 -->
        <el-collapse-item title="传输 (transport)" name="transport">
          <el-form label-width="260px" style="max-width: 760px">
            <el-form-item label="tcpMux">
              <el-switch v-model="form.transport!.tcpMux" />
            </el-form-item>
            <el-form-item label="tcpMuxKeepaliveInterval">
              <el-input-number v-model="form.transport!.tcpMuxKeepaliveInterval" :min="0" />
            </el-form-item>
            <el-form-item label="tcpKeepalive">
              <el-input-number v-model="form.transport!.tcpKeepalive" :min="0" />
            </el-form-item>
            <el-form-item label="maxPoolCount">
              <el-input-number v-model="form.transport!.maxPoolCount" :min="0" />
            </el-form-item>
            <el-form-item label="heartbeatTimeout">
              <el-input-number v-model="form.transport!.heartbeatTimeout" :min="-1" />
            </el-form-item>
            <el-divider content-position="left">QUIC</el-divider>
            <el-form-item label="quic.keepalivePeriod">
              <el-input-number v-model="form.transport!.quic!.keepalivePeriod" :min="0" />
            </el-form-item>
            <el-form-item label="quic.maxIdleTimeout">
              <el-input-number v-model="form.transport!.quic!.maxIdleTimeout" :min="0" />
            </el-form-item>
            <el-form-item label="quic.maxIncomingStreams">
              <el-input-number v-model="form.transport!.quic!.maxIncomingStreams" :min="0" />
            </el-form-item>
            <el-divider content-position="left">TLS</el-divider>
            <el-form-item label="tls.force">
              <el-switch v-model="form.transport!.tls!.force" />
            </el-form-item>
            <el-form-item label="tls.certFile">
              <el-input v-model="form.transport!.tls!.certFile" placeholder="证书文件路径" />
            </el-form-item>
            <el-form-item label="tls.keyFile">
              <el-input v-model="form.transport!.tls!.keyFile" placeholder="私钥文件路径" />
            </el-form-item>
            <el-form-item label="tls.trustedCaFile">
              <el-input v-model="form.transport!.tls!.trustedCaFile" placeholder="CA 证书路径" />
            </el-form-item>
          </el-form>
        </el-collapse-item>

        <!-- WebServer -->
        <el-collapse-item title="WebServer (webServer)" name="webServer">
          <el-form label-width="220px" style="max-width: 720px">
            <el-form-item label="addr">
              <el-input v-model="form.webServer!.addr" placeholder="监听地址" />
            </el-form-item>
            <el-form-item label="port">
              <el-input-number v-model="form.webServer!.port" :min="0" :max="65535" />
            </el-form-item>
            <el-form-item label="user">
              <el-input v-model="form.webServer!.user" placeholder="dashboard 用户名" />
            </el-form-item>
            <el-form-item label="password">
              <el-input
                v-model="form.webServer!.password"
                type="password"
                show-password
                placeholder="dashboard 密码"
              />
            </el-form-item>
            <el-form-item label="assetsDir">
              <el-input v-model="form.webServer!.assetsDir" placeholder="静态资源目录" />
            </el-form-item>
            <el-form-item label="pprofEnable">
              <el-switch v-model="form.webServer!.pprofEnable" />
            </el-form-item>
          </el-form>
        </el-collapse-item>

        <!-- 高级 -->
        <el-collapse-item title="高级" name="advanced">
          <el-form label-width="280px" style="max-width: 760px">
            <el-form-item label="maxPortsPerClient">
              <el-input-number v-model="form.maxPortsPerClient" :min="0" />
              <span class="form-hint">0 表示不限制</span>
            </el-form-item>
            <el-form-item label="userConnTimeout">
              <el-input-number v-model="form.userConnTimeout" :min="0" />
            </el-form-item>
            <el-form-item label="udpPacketSize">
              <el-input-number v-model="form.udpPacketSize" :min="0" />
            </el-form-item>
            <el-form-item label="natholeAnalysisDataReserveHours">
              <el-input-number v-model="form.natholeAnalysisDataReserveHours" :min="0" />
            </el-form-item>
            <el-form-item label="allowPorts">
              <el-input
                v-model="form.allowPorts"
                type="textarea"
                :rows="2"
                placeholder="允许的端口范围，如：1000-2000,3000,4000-5000"
              />
            </el-form-item>
            <el-form-item label="custom404Page">
              <el-input v-model="form.custom404Page" placeholder="自定义 404 页面路径" />
            </el-form-item>
            <el-form-item label="enablePrometheus">
              <el-switch v-model="form.enablePrometheus" />
            </el-form-item>
            <el-form-item label="vhostHTTPTimeout">
              <el-input-number v-model="form.vhostHTTPTimeout" :min="0" />
            </el-form-item>
            <el-divider content-position="left">vhost 监听端口</el-divider>
            <el-form-item label="vhostHTTPPort">
              <el-input-number v-model="form.vhostHTTPPort" :min="0" :max="65535" />
              <span class="form-hint">0=禁用/未提供，修改后需重启 frps 生效</span>
            </el-form-item>
            <el-form-item label="vhostHTTPSPort">
              <el-input-number v-model="form.vhostHTTPSPort" :min="0" :max="65535" />
              <span class="form-hint">0=禁用/未提供，修改后需重启 frps 生效</span>
            </el-form-item>
            <el-form-item label="subDomainHost">
              <el-input v-model="form.subDomainHost" placeholder="如：frps.example.com" />
            </el-form-item>
            <el-form-item label="detailedErrorsToClient">
              <el-switch v-model="form.detailedErrorsToClient" />
            </el-form-item>
          </el-form>
        </el-collapse-item>

        <!-- SSH 隧道网关 -->
        <el-collapse-item title="SSH 隧道网关 (sshTunnelGateway)" name="sshTunnelGateway">
          <el-form label-width="260px" style="max-width: 760px">
            <el-form-item label="bindPort">
              <el-input-number v-model="form.sshTunnelGateway!.bindPort" :min="0" :max="65535" />
            </el-form-item>
            <el-form-item label="privateKeyFile">
              <el-input v-model="form.sshTunnelGateway!.privateKeyFile" placeholder="私钥文件路径" />
            </el-form-item>
            <el-form-item label="autoGenPrivateKeyPath">
              <el-input
                v-model="form.sshTunnelGateway!.autoGenPrivateKeyPath"
                placeholder="自动生成私钥的路径"
              />
            </el-form-item>
            <el-form-item label="authorizedKeysFile">
              <el-input
                v-model="form.sshTunnelGateway!.authorizedKeysFile"
                placeholder="authorized_keys 文件路径"
              />
            </el-form-item>
          </el-form>
        </el-collapse-item>
      </el-collapse>
    </el-card>

    <!-- TOML 预览抽屉 -->
    <el-drawer
      v-model="tomlDrawerVisible"
      title="原始 TOML 预览"
      size="50%"
      direction="rtl"
    >
      <pre class="toml-preview">{{ tomlPreview }}</pre>
    </el-drawer>
  </div>
</template>

<style scoped lang="scss">
.config-header {
  display: flex;
  align-items: center;
  gap: 8px;
}

.page-title {
  font-size: 18px;
  font-weight: 600;
}

.flex-grow {
  flex: 1;
}

.form-hint {
  margin-left: 12px;
  color: #909399;
  font-size: 12px;
}

.toml-preview {
  background: #f5f7fa;
  padding: 16px;
  border-radius: 4px;
  font-family: 'Consolas', 'Monaco', monospace;
  font-size: 13px;
  line-height: 1.6;
  overflow-x: auto;
  white-space: pre-wrap;
  word-break: break-all;
  margin: 0;
}
</style>
