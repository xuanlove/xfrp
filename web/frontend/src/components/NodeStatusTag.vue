<script setup lang="ts">
// 节点状态标签
import type { NodeStatus } from '@/types'

defineProps<{
  status: NodeStatus
  statusText?: string
}>()

// 状态映射到 el-tag 类型
const statusMap: Record<NodeStatus, { type: 'success' | 'warning' | 'danger' | 'info'; label: string }> = {
  healthy: { type: 'success', label: '健康' },
  degraded: { type: 'warning', label: '降级' },
  down: { type: 'danger', label: '离线' },
  unknown: { type: 'info', label: '未知' },
}
</script>

<template>
  <el-tag
    :type="statusMap[status]?.type || 'info'"
    size="small"
    effect="light"
  >
    {{ statusText || statusMap[status]?.label || status }}
  </el-tag>
</template>
