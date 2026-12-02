<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Refresh } from '@element-plus/icons-vue'
import { checkNode } from '@/api/node'
import { checkPublicNode } from '@/api/publicNode'
import type { NodeCheckResult } from '@/types'

const props = defineProps<{ nodeId: number; publicNode?: boolean; hasDashboard: boolean }>()
const emit = defineEmits<{ checked: [] }>()
const loading = ref(false)
const visible = ref(false)
const result = ref<NodeCheckResult>()
const error = ref('')
watch(() => props.nodeId, () => { visible.value = false; result.value = undefined; error.value = '' })

const apiFailure = computed(() => {
  const message = result.value?.api.error ?? ''
  if (/HTTP (401|403)\b/.test(message)) return '认证失败，请核对 Dashboard 用户名和密码。'
  if (/HTTP 404\b/.test(message)) return '接口未找到，请核对 Dashboard 地址与节点类型。'
  if (/certificate|ssl|tls/i.test(message)) return 'TLS 校验失败，请核对证书链和 Dashboard 域名。'
  return '请求失败，请核对 Dashboard 地址和后台到节点的网络。'
})

async function check() {
  const id = props.nodeId
  visible.value = true
  loading.value = true
  result.value = undefined
  error.value = ''
  try {
    const data = await (props.publicNode ? checkPublicNode(id) : checkNode(id))
    if (id !== props.nodeId) return
    result.value = data
    emit('checked')
  } catch (e) {
    if (id === props.nodeId) error.value = e instanceof Error ? e.message : '检测失败'
  } finally {
    loading.value = false
  }
}

const labels: Record<string, string> = {
  healthy: '健康',
  degraded: '部分可用',
  down: '不可达',
  offline: '离线',
  online: '在线',
  unknown: '未确认',
}
</script>

<template>
  <el-button :icon="Refresh" :loading="loading" @click="check">立即检测</el-button>
  <el-dialog v-model="visible" title="节点检测结果" width="min(560px, 92vw)" append-to-body>
    <p v-if="loading" role="status">正在从管理后台检测节点…</p>
    <el-alert v-else-if="error" type="error" :title="error" :closable="false" show-icon />
    <el-descriptions v-else-if="result" :column="1" border>
      <el-descriptions-item label="综合状态">
        <el-tag :type="['healthy', 'online'].includes(result.raw_status ?? result.status) ? 'success' : 'warning'">
          {{ labels[result.raw_status ?? result.status] ?? result.status }}
        </el-tag>
      </el-descriptions-item>
      <el-descriptions-item label="TCP 端口">
        {{ result.tcp.ok ? '可达 · ' + result.tcp.latency_ms + ' ms' : '不可达，请检查监听端口和防火墙。' }}
      </el-descriptions-item>
      <el-descriptions-item label="Dashboard">
        <template v-if="result.api.ok">接口可访问 · {{ result.api.response_ms }} ms</template>
        <template v-else-if="!result.tcp.ok">TCP 不可达，本次未检测</template>
        <template v-else-if="!hasDashboard">未配置 Dashboard API 地址</template>
        <template v-else>{{ apiFailure }}</template>
      </el-descriptions-item>
      <el-descriptions-item label="frp 端口核对">
        {{ result.frp_check?.detail || '本次未取得核对结果' }}
      </el-descriptions-item>
    </el-descriptions>
    <template #footer>
      <el-button @click="visible = false">关闭</el-button>
      <el-button type="primary" :loading="loading" @click="check">重新检测</el-button>
    </template>
  </el-dialog>
</template>
