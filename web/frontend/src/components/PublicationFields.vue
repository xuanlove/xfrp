<script setup lang="ts">
import { computed, ref } from 'vue'
import { options, publicDashboard, updateFields } from '@/utils/publication'

const props = defineProps<{
  modelValue?: number
  visible: boolean
  name: string
  address: string
  port: number
  dashboard?: string
  region: string
  description?: string
  hasToken: boolean
  hasLogin: boolean
}>()
const emit = defineEmits<{ 'update:modelValue': [number] }>()
const preview = ref(false)
const allowed = (bit: number) => Boolean((props.modelValue || 0) & bit)
function update(item: typeof options[number], value: boolean) {
  const fields = props.modelValue || 0
  emit('update:modelValue', updateFields(fields, item, value))
}
const url = computed(() => publicDashboard(props.dashboard || ''))
</script>

<template>
  <el-form-item label="访客可见范围">
    <div class="publication">
      <div class="choices">
        <el-checkbox v-for="item in options" :key="item.bit" :model-value="allowed(item.bit)"
          :disabled="!visible || (!!item.requires && !allowed(item.requires))"
          @change="update(item, Boolean($event))">{{ item.label }}</el-checkbox>
      </div>
      <p>目录仅展示基本信息。关闭地址或面板入口会同时取消关联的 Token 授权。</p>
      <el-alert v-if="visible && (allowed(2) || allowed(8))" :closable="false" type="warning"
        title="匿名访客也能获取已授权的凭据。撤销公开后，建议轮换已发出的凭据。" />
      <el-button plain type="primary" @click="preview = true">以访客身份预览</el-button>
    </div>
    <el-dialog v-model="preview" title="访客预览 · 保存后的公开范围" width="min(480px, 92vw)" append-to-body>
      <el-empty v-if="!visible" description="该节点未开放或尚未通过审核，访客不可见" />
      <template v-else>
        <h3>{{ name || '未命名节点' }}</h3>
        <p>{{ region || '未填写地区' }} · {{ description || '暂无介绍' }}</p>
        <el-descriptions :column="1" border>
          <el-descriptions-item label="连接地址">{{ allowed(1) ? address + ':' + port : '不公开' }}</el-descriptions-item>
          <el-descriptions-item label="连接 Token">{{ allowed(2) && hasToken ? '访客可查看并复制' : '不提供' }}</el-descriptions-item>
          <el-descriptions-item label="Dashboard">{{ allowed(4) && url ? url : '不提供' }}</el-descriptions-item>
          <el-descriptions-item label="免密访问">{{ allowed(8) && url && hasLogin ? '允许匿名访问' : '不提供' }}</el-descriptions-item>
        </el-descriptions>
        <p>预览说明凭据是否公开，不在此处显示明文。</p>
      </template>
    </el-dialog>
  </el-form-item>
</template>

<style scoped>
.publication { width: 100%; }
.choices { display: flex; flex-wrap: wrap; gap: 0 16px; }
.choices .el-checkbox { margin-right: 0; }
.publication p { color: var(--el-text-color-secondary); line-height: 1.6; margin: 4px 0 10px; }
.publication .el-alert { margin: 6px 0 12px; }
</style>
