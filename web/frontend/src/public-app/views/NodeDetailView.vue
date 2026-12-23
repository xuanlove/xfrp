<script setup lang="ts">
import QualityPanel from '../QualityPanel.vue'
// 节点详情页
import { onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowLeft, Location, DataLine, CircleCheck, Promotion, Link, CopyDocument, Key } from '@element-plus/icons-vue'
import { getPublicNode, type PublicNodeItem } from '../api'
import { formatBytes } from '../../utils/format'

const route = useRoute()
const router = useRouter()
const node = ref<PublicNodeItem | null>(null)
const loading = ref(false)

async function loadNode() {
  const id = Number(route.params.id)
  if (!id) {
    ElMessage.error('无效的节点 ID')
    router.push('/')
    return
  }
  loading.value = true
  try {
    node.value = await getPublicNode(id)
  } catch (e: any) {
    ElMessage.error(e.message || '加载节点详情失败')
    router.push('/')
  } finally {
    loading.value = false
  }
}

function tagType(tag: string) {
  return tag === 'official' ? 'danger' : 'primary'
}

function tagLabel(tag: string) {
  return tag === 'official' ? '官方节点' : '社区节点'
}

function statusType(status: string) {
  if (status === 'online') return 'success'
  if (status === 'offline') return 'danger'
  return 'info'
}

function statusLabel(status: string) {
  if (status === 'online') return '在线'
  if (status === 'offline') return '离线'
  return '未知'
}

// 安全校验 URL，只允许 http/https 协议，防止 javascript: 等危险协议注入
function sanitizeUrl(url: string | undefined): string {
  if (!url) return ''
  if (url.startsWith('http://') || url.startsWith('https://')) return url
  return ''
}

// 复制连接信息
async function handleCopyText(text: string) {
  if (!text) return
  try {
    await navigator.clipboard.writeText(text)
    ElMessage.success('已复制')
  } catch {
    ElMessage.error('复制失败，请手动复制')
  }
}

onMounted(loadNode)
</script>

<template>
  <div class="detail-view" v-loading="loading">
    <div class="back-bar">
      <el-button :icon="ArrowLeft" text @click="router.push('/')">返回列表</el-button>
    </div>

    <template v-if="node">
      <el-card shadow="never">
        <!-- 节点标题 -->
        <div class="detail-header">
          <h1 class="detail-header__title">{{ node.name }}</h1>
          <div class="detail-header__tags">
            <el-tag :type="tagType(node.tag)" effect="dark" size="large">
              {{ tagLabel(node.tag) }}
            </el-tag>
            <el-tag v-if="!['disabled','new','stale'].includes(node.quality?.state)" :type="statusType(node.status)" size="large">
              {{ statusLabel(node.status) }}
            </el-tag>
            <el-tag v-if="node.is_free" type="success" effect="plain" size="large">免费</el-tag>
            <el-tag v-else type="warning" effect="plain" size="large">付费</el-tag>
          </div>
        </div>

        <el-divider />

        <QualityPanel :quality="node.quality" detail />
        <!-- 基本信息 -->
        <el-descriptions :column="2" border>
          <el-descriptions-item label="节点类型">
            {{ node.frp_type_text || '-' }}
          </el-descriptions-item>
          <el-descriptions-item v-if="node.server_addr" label="服务器地址">
            <span class="detail-addr">{{ node.server_addr }}:{{ node.server_port }}</span>
            <el-button
              text
              type="primary"
              size="small"
              :icon="CopyDocument"
              @click="handleCopyText(node.server_addr + ':' + node.server_port)"
            >复制</el-button>
          </el-descriptions-item>
          <el-descriptions-item v-if="node.has_token" label="Token">
            <template v-if="node.has_token">
              <span class="detail-token">{{ node.token }}</span>
              <el-button
                text
                type="primary"
                size="small"
                :icon="CopyDocument"
                @click="handleCopyText(node.token)"
              >复制</el-button>
            </template>
            <span v-else>-</span>
          </el-descriptions-item>
          <el-descriptions-item label="区域">
            <el-icon><Location /></el-icon>
            {{ node.region || '-' }}
          </el-descriptions-item>
          <el-descriptions-item label="国家/地区">
            {{ node.country || '-' }}
          </el-descriptions-item>
          <el-descriptions-item label="状态">
            <el-tag v-if="!['disabled','new','stale'].includes(node.quality?.state)" :type="statusType(node.status)" size="small">{{ statusLabel(node.status) }}</el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="代理数">
            <el-icon><DataLine /></el-icon>
            {{ node.proxy_count ?? '-' }}
          </el-descriptions-item>
          <el-descriptions-item label="入站流量">
            <el-icon color="#67c23a"><CircleCheck /></el-icon>
            {{ formatBytes(node.traffic_in) }}
          </el-descriptions-item>
          <el-descriptions-item label="出站流量">
            <el-icon color="#e6a23c"><Promotion /></el-icon>
            {{ formatBytes(node.traffic_out) }}
          </el-descriptions-item>
          <el-descriptions-item label="vhost HTTP 端口">
            <template v-if="node.vhost_http_port">
              <span class="detail-addr">{{ node.vhost_http_port }}</span>
              <el-button
                text
                type="primary"
                size="small"
                :icon="CopyDocument"
                @click="handleCopyText(String(node.vhost_http_port))"
              >复制</el-button>
            </template>
            <span v-else>未启用</span>
          </el-descriptions-item>
          <el-descriptions-item label="vhost HTTPS 端口">
            <template v-if="node.vhost_https_port">
              <span class="detail-addr">{{ node.vhost_https_port }}</span>
              <el-button
                text
                type="primary"
                size="small"
                :icon="CopyDocument"
                @click="handleCopyText(String(node.vhost_https_port))"
              >复制</el-button>
            </template>
            <span v-else>未启用</span>
          </el-descriptions-item>
          <el-descriptions-item label="带宽限制">
            {{ node.bandwidth_limit || '不限' }}
          </el-descriptions-item>
          <el-descriptions-item v-if="node.dashboard_url" label="Dashboard">
            <a
              v-if="sanitizeUrl(node.dashboard_url)"
              :href="sanitizeUrl(node.dashboard_url) + (node.dashboard_token ? '?token=' + encodeURIComponent(node.dashboard_token) : '')"
              target="_blank"
              rel="noopener noreferrer"
              class="detail-link"
            >
              <el-icon><Link /></el-icon>
              {{ node.dashboard_token ? '免密访问 Dashboard' : '访问 Dashboard' }}
            </a>
            <span v-else>-</span>
          </el-descriptions-item>
        </el-descriptions>

        <!-- 描述 -->
        <div v-if="node.description" class="detail-desc">
          <h3 class="detail-desc__title">节点描述</h3>
          <p class="detail-desc__text">{{ node.description }}</p>
        </div>

        <!-- 使用提示 -->
        <el-alert
          class="detail-tip"
          type="info"
          :closable="false"
          show-icon
        >
          <template #title>
            如需使用此节点，请在 frpc 客户端的「XFrp 一键配置」中输入此节点 ID：{{ node.id }}
          </template>
        </el-alert>
      </el-card>
    </template>
  </div>
</template>

<style scoped lang="scss">
.back-bar {
  margin-bottom: 16px;
}

.detail-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 12px;

  &__title {
    margin: 0;
    font-size: 24px;
    font-weight: 700;
    color: #303133;
  }

  &__tags {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
  }
}

.detail-addr {
  font-family: monospace;
  margin-right: 8px;
}

.detail-token {
  font-family: monospace;
  font-size: 12px;
  margin-right: 8px;
  word-break: break-all;
}

.detail-link {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  color: #409eff;
  text-decoration: none;

  &:hover {
    text-decoration: underline;
  }
}

.detail-desc {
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

.detail-tip {
  margin-top: 20px;
}

@media (max-width: 768px) {
  .detail-header {
    flex-direction: column;
    align-items: flex-start;
  }

  :deep(.el-descriptions) {
    .el-descriptions__body .el-descriptions__table {
      table-layout: fixed;
    }
  }
}
</style>
