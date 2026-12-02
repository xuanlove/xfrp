<script setup lang="ts">
// 节点标签徽章
import type { NodeTag } from '@/types'

defineProps<{
  tag: NodeTag
  tagText?: string
}>()

// 标签映射：official=红色, public=蓝色, private=灰色
const tagMap: Record<NodeTag, { type: 'danger' | 'primary' | 'info'; label: string }> = {
  official: { type: 'danger', label: '官方' },
  public: { type: 'primary', label: '公共' },
  private: { type: 'info', label: '私有' },
}
</script>

<template>
  <el-tag
    :type="tagMap[tag]?.type || 'info'"
    size="small"
    effect="dark"
  >
    {{ tagText || tagMap[tag]?.label || tag }}
  </el-tag>
</template>
