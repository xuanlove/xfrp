<script setup lang="ts">
// 公共节点详情（只读）
import RevisionHistory from './RevisionHistory.vue'
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowLeft, Edit, Setting, CopyDocument } from '@element-plus/icons-vue'
import { getPublicNode } from '@/api/publicNode'
import NodeHealthCheck from '@/components/NodeHealthCheck.vue'
import ConfigDeploymentStatus from '@/components/ConfigDeploymentStatus.vue'
import { useAuthStore } from '@/stores/auth'
import { formatBytes, formatDateTime } from '@/utils/format'
import type { PublicNode } from '@/types'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()

const nodeId = computed(() => Number(route.params.id))
const node = ref<PublicNode | null>(null)
const loading = ref(false)
const statusRefresh = ref(0)

const isAdmin = computed(() => auth.canManageAllPublicNodes)
const isOwner = computed(() =>
  auth.user && node.value && node.value.submitter_id === auth.user.id
)
// 可编辑/下发配置：管理员或提交者
const canManage = computed(() => isAdmin.value || isOwner.value)

const auditStatusMap: Record<string, { type: 'warning' | 'success' | 'danger'; label: string }> = {
  pending: { type: 'warning', label: '待审核' },
  approved: { type: 'success', label: '已通过' },
  rejected: { type: 'danger', label: '已拒绝' },
}
const statusMap: Record<string, { type: 'success' | 'danger' | 'info'; label: string }> = {
  online: { type: 'success', label: '在线' },
  offline: { type: 'danger', label: '离线' },
  unknown: { type: 'info', label: '未知' },
}

async function loadNode() {
  loading.value = true
  try {
    node.value = await getPublicNode(nodeId.value)
  } catch (e: any) {
    ElMessage.error(e.message || '加载节点详情失败')
    router.push('/public-nodes')
  } finally {
    loading.value = false
  }
}

function refreshAfterCheck() {
  statusRefresh.value++
  void loadNode()
}

async function handleCopy(text: string) {
  if (!text) return
  try {
    await navigator.clipboard.writeText(text)
    ElMessage.success('已复制')
  } catch {
    ElMessage.error('复制失败，请手动复制')
  }
}

// 安全校验 URL，只允许 http/https
function sanitizeUrl(url: string | undefined): string {
  if (!url) return ''
  return url.startsWith('http://') || url.startsWith('https://') ? url : ''
}

onMounted(loadNode)
</script>

<template>
  <div class="app-container" v-loading="loading">
    <el-card shadow="never">
      <template #header>
        <div class="flex-between">
          <div class="flex-start">
            <el-button :icon="ArrowLeft" text @click="router.push('/public-nodes')">返回</el-button>
            <span class="card-title">{{ node?.name || '公共节点详情' }}</span>
            <el-tag v-if="node" :type="node.tag === 'official' ? 'danger' : 'primary'" size="small" effect="dark">
              {{ node.tag === 'official' ? '官方' : '公共' }}
            </el-tag>
            <el-tag v-if="node" :type="statusMap[node.status]?.type" size="small">
              {{ statusMap[node.status]?.label || node.status }}
            </el-tag>
            <el-tag v-if="node" :type="node.frp_type === 'xfrp' ? 'success' : 'info'" size="small">
              {{ node.frp_type === 'xfrp' ? 'XFrp' : 'frp' }}
            </el-tag>
            <el-tag v-if="node" :type="auditStatusMap[node.audit_status]?.type" size="small">
              {{ auditStatusMap[node.audit_status]?.label || node.audit_status }}
            </el-tag>
          </div>
          <div v-if="canManage" class="flex-start">
            <NodeHealthCheck v-if="node" :key="nodeId" :node-id="nodeId" public-node
              :has-dashboard="Boolean(node.api_base_url)" @checked="refreshAfterCheck" />
            <el-button
              v-if="node?.frp_type === 'xfrp'"
              type="primary"
              size="small"
              :icon="Setting"
              @click="router.push(`/public-nodes/${nodeId}/config`)"
            >
              配置
            </el-button>
            <el-button v-if="isAdmin" type="primary" size="small" plain :icon="Edit" @click="router.push(`/public-nodes/${nodeId}/edit`)">
              编辑
            </el-button>
          </div>
        </div>
      </template>

      <RevisionHistory v-if="node && canManage" :node="node" :owner="!!isOwner" manage @changed="loadNode" />

      <ConfigDeploymentStatus v-if="canManage && node?.frp_type === 'xfrp'"
        :node-id="nodeId" public-node :refresh-key="statusRefresh" />

      <template v-if="node">
        <el-descriptions :column="2" border>
          <el-descriptions-item label="节点名称">{{ node.name }}</el-descriptions-item>
          <el-descriptions-item label="标签">
            {{ node.tag === 'official' ? '官方' : '公共' }}
          </el-descriptions-item>
          <el-descriptions-item v-if="node.server_addr" label="服务器地址">
            <span class="mono">{{ node.server_addr }}:{{ node.server_port }}</span>
            <el-button text type="primary" size="small" :icon="CopyDocument" @click="handleCopy(`${node.server_addr}:${node.server_port}`)">
              复制
            </el-button>
          </el-descriptions-item>
          <el-descriptions-item label="区域">
            {{ [node.region, node.country].filter(Boolean).join(' · ') || '-' }}
          </el-descriptions-item>
          <el-descriptions-item label="在线状态">
            <el-tag :type="statusMap[node.status]?.type" size="small">
              {{ statusMap[node.status]?.label || node.status }}
            </el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="审核状态">
            <el-tag :type="auditStatusMap[node.audit_status]?.type" size="small">
              {{ auditStatusMap[node.audit_status]?.label || node.audit_status }}
            </el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="FRP 类型">
            {{ node.frp_type === 'xfrp' ? 'XFrp' : '官方 frp' }}
          </el-descriptions-item>
          <el-descriptions-item label="免费">
            <el-tag :type="node.is_free ? 'success' : 'info'" size="small">
              {{ node.is_free ? '免费' : '付费' }}
            </el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="Token">
            <el-tag v-if="node.has_token" type="success" size="small">已配置</el-tag>
            <span v-else>-</span>
          </el-descriptions-item>          <el-descriptions-item label="带宽限制">
            {{ node.bandwidth_limit || '不限' }}
          </el-descriptions-item>
          <el-descriptions-item label="代理数">{{ node.proxy_count ?? '-' }}</el-descriptions-item>
          <el-descriptions-item label="流量(入/出)">
            {{ formatBytes(node.traffic_in) }} / {{ formatBytes(node.traffic_out) }}
          </el-descriptions-item>
          <el-descriptions-item label="Dashboard">
            <a
              v-if="sanitizeUrl(node.dashboard_url)"
              :href="sanitizeUrl(node.dashboard_url)"
              target="_blank"
              rel="noopener noreferrer"
              class="link"
            >
              {{ node.dashboard_url }}
            </a>
            <span v-else>-</span>
          </el-descriptions-item>
          <el-descriptions-item label="提交者">
            {{ node.submitter_name || (node.submitter_id ? `用户 #${node.submitter_id}` : '平台') }}
          </el-descriptions-item>
          <el-descriptions-item label="创建时间">{{ formatDateTime(node.create_time) }}</el-descriptions-item>
        </el-descriptions>

        <div v-if="node.description" class="desc-block">
          <h3 class="desc-block__title">节点描述</h3>
          <p class="desc-block__text">{{ node.description }}</p>
        </div>

        <el-alert
          v-if="node.audit_remark"
          class="mt-16"
          type="info"
          :closable="false"
          show-icon
          :title="`审核备注：${node.audit_remark}`"
        />
      </template>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.card-title {
  font-size: 16px;
  font-weight: 600;
  margin-left: 8px;
}

.mono {
  font-family: 'Courier New', monospace;
  margin-right: 8px;
  word-break: break-all;
}

.link {
  color: #409eff;
  text-decoration: none;
  &:hover {
    text-decoration: underline;
  }
}

.desc-block {
  margin-top: 24px;

  &__title {
    margin: 0 0 8px;
    font-size: 16px;
    font-weight: 600;
    color: #303133;
  }

  &__text {
    margin: 0;
    color: #606266;
    line-height: 1.6;
    white-space: pre-wrap;
  }
}
</style>
