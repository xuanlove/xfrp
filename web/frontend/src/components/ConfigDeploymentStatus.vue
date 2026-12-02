<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Refresh } from '@element-plus/icons-vue'
import { getConfigDeploymentStatus } from '@/api/nodeConfig'
import { formatDateTime } from '@/utils/format'
import type { ConfigDeploymentStatus } from '@/types'

const props = withDefaults(defineProps<{
  nodeId: number
  publicNode?: boolean
  active?: boolean
  refreshKey?: number
  canRefreshConfig?: boolean
}>(), { publicNode: false, active: true, refreshKey: 0 })
const emit = defineEmits<{ settled: []; refreshConfig: [] }>()

const status = ref<ConfigDeploymentStatus | null>(null)
const loading = ref(false)
const error = ref('')
const polling = ref(false)
const latest = computed(() => status.value?.latest)
const heartbeatAge = computed(() => {
  const age = Date.now() - new Date(status.value?.last_heartbeat_at?.replace(' ', 'T') ?? '').getTime()
  return Number.isFinite(age) && age >= 0 ? Math.floor(age / 1000) : null
})
let generation = 0
let timer: ReturnType<typeof setTimeout> | undefined

function stop() {
  generation++
  clearTimeout(timer)
  polling.value = false
  loading.value = false
}

function refresh() {
  stop()
  const request = generation
  const deadline = Date.now() + 120_000
  async function read() {
    loading.value = true
    error.value = ''
    try {
      const next = await getConfigDeploymentStatus(props.nodeId, props.publicNode)
      if (request !== generation) return
      const previous = status.value?.latest
      status.value = next
      polling.value = next.latest?.status === 'pending' && Date.now() < deadline
      if (polling.value) {
        timer = setTimeout(read, 5000)
      } else if (previous?.status === 'pending' && previous.version === next.latest?.version) {
        if (next.latest.status !== 'pending') emit('settled')
      }
    } catch (e) {
      if (request !== generation) return
      error.value = e instanceof Error ? e.message : '读取配置状态失败'
      polling.value = false
    } finally {
      if (request === generation) loading.value = false
    }
  }
  if (props.active && props.nodeId > 0) void read()
}

watch(() => [props.nodeId, props.publicNode], () => { status.value = null })
watch(() => [props.nodeId, props.publicNode, props.active, props.refreshKey], refresh, { immediate: true })
onBeforeUnmount(stop)

const attemptLabel = computed(() => {
  const current = latest.value
  if (!current) return ''
  if (current.status === 'pending') {
    return current.version === status.value?.platform_version ? '已保存，等待节点确认' : '等待保存确认'
  }
  if (current.status === 'failed') return '下发失败'
  return current.status === 'rolled_back' ? '已回滚' : '已确认生效'
})
</script>

<template>
  <el-card shadow="never" class="deployment-status">
    <template #header>
      <div class="status-heading">
        <strong>配置下发状态</strong>
        <el-button :icon="Refresh" size="small" :loading="loading" @click="refresh">刷新状态</el-button>
      </div>
    </template>
    <el-alert v-if="error" type="error" :title="error" :closable="false" show-icon />
    <template v-if="status">
      <dl class="status-grid">
        <div>
          <dt>平台保存版本</dt>
          <dd>{{ status.platform_version ? 'v' + status.platform_version : '未保存' }}</dd>
        </div>
        <div>
          <dt>最近确认生效</dt>
          <dd>{{ status.confirmed_version ? 'v' + status.confirmed_version : '暂无确认' }}</dd>
          <dd v-if="status.confirmed_at" class="status-time">{{ formatDateTime(status.confirmed_at) }}</dd>
        </div>
        <div>
          <dt>最后心跳</dt>
          <dd class="status-time">{{ status.last_heartbeat_at ? formatDateTime(status.last_heartbeat_at) : '暂无上报' }}</dd>
          <dd v-if="heartbeatAge !== null" class="status-time">读取时已过去 {{ heartbeatAge }} 秒</dd>
        </div>
        <div>
          <dt>最后检测</dt>
          <dd class="status-time">{{ status.last_check_at ? formatDateTime(status.last_check_at) : '暂无记录' }}</dd>
        </div>
      </dl>
      <div v-if="latest" class="attempt-row">
        <span>最近下发 <strong>v{{ latest.version }}</strong></span>
        <el-tag :type="latest.status === 'failed' ? 'danger' : latest.status === 'pending' ? 'warning' : 'success'">
          {{ attemptLabel }}
        </el-tag>
        <span v-if="latest.operator" class="status-time">{{ latest.operator }}</span>
        <span class="status-time">{{ formatDateTime(latest.created_at) }}</span>
      </div>
      <div v-if="status.rejected_version" class="attempt-row">
        <p class="status-time">
          v{{ status.rejected_version }} 启动失败，节点已自动恢复。
          {{ status.published_version ? '当前可下发版本 v' + status.published_version : '暂无可下发的历史版本' }}
        </p>
        <el-button v-if="canRefreshConfig" size="small" @click="emit('refreshConfig')">读取恢复后的配置</el-button>
      </div>
      <p v-else-if="latest?.status === 'failed'" class="status-time">先检测 Dashboard 连通性和凭据，再核对节点日志。</p>
      <p v-else-if="latest?.status === 'pending'" class="status-time" role="status">
        {{ latest.has_error ? '下发或重启请求返回异常，可核对节点日志。' : '' }}
        {{ polling ? '正在等待节点上报确认。' : !error ? '自动刷新已结束，可手动刷新状态。' : '' }}
      </p>
    </template>
    <p v-else-if="!error" class="status-time">正在读取配置状态…</p>
  </el-card>
</template>

<style scoped>
.deployment-status { margin-bottom: 16px; }
.status-heading, .attempt-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; }
.status-heading { justify-content: space-between; }
.status-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(148px, 1fr));
  gap: 16px;
  margin: 0 0 12px;
}
dt, .status-time { color: var(--el-text-color-secondary); font-size: 13px; }
dd { margin: 4px 0 0; overflow-wrap: anywhere; }
.attempt-row { padding-top: 12px; border-top: 1px solid var(--el-border-color-lighter); }
</style>
