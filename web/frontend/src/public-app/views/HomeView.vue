<script setup lang="ts">
import QualityPanel from '../QualityPanel.vue'
// 首页 - 公共节点列表
import { onMounted, reactive, ref, computed } from 'vue'
import { useRouter } from 'vue-router'
import { Search, Refresh, Promotion, DataLine, Location, CircleCheck, CircleClose, CopyDocument, Link, Key, Lock, Monitor } from '@element-plus/icons-vue'
import { listPublicNodes, listFeaturedNodes, type PublicNodeItem, type PublicNodeListQuery, type FeaturedNodeItem } from '../api'
import { useSiteSettings } from '../siteSettings'
import { formatBytes } from '../../utils/format'

const router = useRouter()
const list = ref<PublicNodeItem[]>([])
const total = ref(0)
const loading = ref(false)

// 自营节点（后台节点管理中标记公开显示的节点，置顶展示）
const featured = ref<FeaturedNodeItem[]>([])
const featuredLoading = ref(false)

const site = useSiteSettings()
const siteTitle = computed(() => site.value?.site_title || 'XFrp 公共节点目录')
const siteDescription = computed(() => site.value?.site_description || '')

const query = reactive<PublicNodeListQuery>({
  page: 1,
  page_size: 20,
  keyword: '',
  tag: undefined,
  region: '',
  status: undefined,
})

// 统计信息
const stats = computed(() => {
  const official = list.value.filter((n) => n.tag === 'official').length
  const online = list.value.filter((n) => n.quality?.state === 'recent').length
  const totalProxies = list.value.reduce((sum, n) => sum + (n.proxy_count || 0), 0)
  return { official, online, totalProxies, total: total.value }
})

async function loadList() {
  loading.value = true
  try {
    const resp = await listPublicNodes(query)
    list.value = resp.items || []
    total.value = resp.total || 0
  } catch (e: any) {
    ElMessage.error(e.message || '加载节点列表失败')
  } finally {
    loading.value = false
  }
}

async function loadFeatured() {
  featuredLoading.value = true
  try {
    featured.value = await listFeaturedNodes()
  } catch {
    // 精选节点加载失败不影响主列表
    featured.value = []
  } finally {
    featuredLoading.value = false
  }
}

function handleSearch() {
  query.page = 1
  loadList()
}

function handleReset() {
  query.keyword = ''
  query.tag = undefined
  query.region = ''
  query.status = undefined
  query.page = 1
  loadList()
}

function handlePageChange(p: number) {
  query.page = p
  loadList()
}

function goToDetail(id: number) {
  router.push(`/nodes/${id}`)
}

function tagType(tag: string) {
  return tag === 'official' ? 'danger' : 'primary'
}

function tagLabel(tag: string) {
  return tag === 'official' ? '官方' : '社区'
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

function featuredStatusType(status: string) {
  if (status === 'healthy') return 'success'
  if (status === 'degraded') return 'warning'
  if (status === 'down') return 'danger'
  return 'info'
}

function featuredStatusLabel(status: string) {
  if (status === 'healthy') return '健康'
  if (status === 'degraded') return '降级'
  if (status === 'down') return '离线'
  return '未知'
}

// 汇总代理类型统计
function totalProxies(counts?: Record<string, number>): number {
  if (!counts) return 0
  return Object.values(counts).reduce((sum, n) => sum + (Number(n) || 0), 0)
}

// 复制连接配置文本
async function handleCopyText(text: string) {
  if (!text) return
  try {
    await navigator.clipboard.writeText(text)
    ElMessage.success('已复制')
  } catch {
    ElMessage.error('复制失败，请手动复制')
  }
}

// 拼接 Dashboard 免密访问链接（带 ?token=）
function dashboardUrl(node: FeaturedNodeItem): string {
  if (!node.dashboard_url) return ''
  if (node.dashboard_token) {
    const sep = node.dashboard_url.includes('?') ? '&' : '?'
    return `${node.dashboard_url}${sep}token=${encodeURIComponent(node.dashboard_token)}`
  }
  return node.dashboard_url
}

onMounted(() => {
  loadList()
  loadFeatured()
})
</script>

<template>
  <div class="home-view">
    <!-- 网站介绍 -->
    <div v-if="siteDescription" class="site-hero">
      <h1 class="site-hero__title">{{ siteTitle }}</h1>
      <p class="site-hero__desc">{{ siteDescription }}</p>
    </div>

    <!-- 自营节点（置顶） -->
    <div v-if="featured.length > 0" class="featured-section">
      <div class="featured-section__header">
        <el-icon color="#ff9500"><Promotion /></el-icon>
        <span class="featured-section__title">自营节点</span>
      </div>
      <div v-loading="featuredLoading" class="featured-grid">
        <div v-for="node in featured" :key="node.id" class="featured-card">
          <div class="featured-card__header">
            <span class="featured-card__name">{{ node.name }}</span>
            <div class="featured-card__tags">
              <el-tag type="warning" size="small" effect="dark">自营</el-tag>
              <el-tag :type="featuredStatusType(node.status)" size="small">
                {{ featuredStatusLabel(node.status) }}
              </el-tag>
            </div>
          </div>

          <div class="featured-card__body">
            <div class="featured-card__row">
              <el-icon><Location /></el-icon>
              <span>{{ node.region || node.country || '未知区域' }}</span>
            </div>
            <!-- 连接配置 -->
            <div v-if="node.connect.server_addr" class="featured-card__row">
              <el-icon color="#409eff"><Link /></el-icon>
              <span class="featured-card__addr">
                {{ node.connect.server_addr }}:{{ node.connect.server_port }}
              </span>
              <el-button
                text
                type="primary"
                size="small"
                :icon="CopyDocument"
                @click.stop="handleCopyText(node.connect.server_addr + ':' + node.connect.server_port)"
              >复制</el-button>
            </div>
            <div v-if="node.connect.token" class="featured-card__row">
              <el-icon color="#409eff"><Key /></el-icon>
              <span class="featured-card__token" :title="node.connect.token">
                Token：{{ node.connect.token }}
              </span>
              <el-button
                text
                type="primary"
                size="small"
                :icon="CopyDocument"
                @click.stop="handleCopyText(node.connect.token)"
              >复制</el-button>
            </div>
            <div v-if="node.connect.tls" class="featured-card__row">
              <el-icon color="#67c23a"><Lock /></el-icon>
              <span>已启用 TLS</span>
            </div>
          </div>

          <!-- 状态信息 -->
          <div v-if="node.stats" class="featured-card__stats">
            <div class="featured-card__stat">
              <span class="featured-card__stat-label">客户端</span>
              <span class="featured-card__stat-value">{{ node.stats.client_counts }}</span>
            </div>
            <div class="featured-card__stat">
              <span class="featured-card__stat-label">连接</span>
              <span class="featured-card__stat-value">{{ node.stats.cur_conns }}</span>
            </div>
            <div class="featured-card__stat">
              <span class="featured-card__stat-label">代理</span>
              <span class="featured-card__stat-value">{{ totalProxies(node.stats.proxy_type_counts) }}</span>
            </div>
            <div class="featured-card__stat">
              <span class="featured-card__stat-label">版本</span>
              <span class="featured-card__stat-value">{{ node.frps_version || '-' }}</span>
            </div>
          </div>
          <div v-else class="featured-card__row featured-card__row--muted">
            <el-icon color="#909399"><DataLine /></el-icon>
            <span>版本：frps {{ node.frps_version || '-' }}</span>
          </div>

          <a
            v-if="node.dashboard_url"
            class="featured-card__dashboard"
            :href="dashboardUrl(node)"
            target="_blank"
            rel="noopener"
            @click.stop
          >
            <el-icon><Monitor /></el-icon>
            <span>Dashboard 面板</span>
            <el-tag v-if="node.dashboard_token" type="success" size="small" effect="dark">免密登录</el-tag>
          </a>

          <div v-if="node.description" class="featured-card__desc">
            {{ node.description }}
          </div>
          <div class="featured-card__footer">
            <el-tag v-if="node.is_free" type="success" size="small" effect="plain">免费</el-tag>
            <el-tag v-else type="warning" size="small" effect="plain">付费</el-tag>
            <span v-if="node.bandwidth_limit" class="featured-card__bw">
              带宽：{{ node.bandwidth_limit }}
            </span>
          </div>
        </div>
      </div>
    </div>

    <!-- 统计卡片 -->
    <div class="stats-row">
      <el-card shadow="hover" class="stat-card">
        <div class="stat-card__inner">
          <el-icon class="stat-card__icon" color="#409eff"><DataLine /></el-icon>
          <div class="stat-card__content">
            <div class="stat-card__value">{{ stats.total }}</div>
            <div class="stat-card__label">节点总数</div>
          </div>
        </div>
      </el-card>
      <el-card shadow="hover" class="stat-card">
        <div class="stat-card__inner">
          <el-icon class="stat-card__icon" color="#67c23a"><CircleCheck /></el-icon>
          <div class="stat-card__content">
            <div class="stat-card__value">{{ stats.online }}</div>
            <div class="stat-card__label">近期可用（当前页）</div>
          </div>
        </div>
      </el-card>
      <el-card shadow="hover" class="stat-card">
        <div class="stat-card__inner">
          <el-icon class="stat-card__icon" color="#f56c6c"><Promotion /></el-icon>
          <div class="stat-card__content">
            <div class="stat-card__value">{{ stats.official }}</div>
            <div class="stat-card__label">官方节点（当前页）</div>
          </div>
        </div>
      </el-card>
    </div>

    <!-- 筛选栏 -->
    <el-card shadow="never" class="filter-card">
      <el-form :inline="true" @submit.prevent="handleSearch">
        <el-form-item label="搜索">
          <el-input
            v-model="query.keyword as string"
            placeholder="节点名称"
            clearable
            style="width: 200px"
            @keyup.enter="handleSearch"
          />
        </el-form-item>
        <el-form-item label="类型">
          <el-select v-model="query.tag" placeholder="全部" clearable style="width: 120px">
            <el-option label="官方节点" value="official" />
            <el-option label="社区节点" value="public" />
          </el-select>
        </el-form-item>
        <el-form-item label="区域">
          <el-input
            v-model="query.region as string"
            placeholder="区域"
            clearable
            style="width: 120px"
          />
        </el-form-item>
        <el-form-item label="状态">
          <el-select v-model="query.status" placeholder="全部" clearable style="width: 120px">
            <el-option label="近期可用" value="recent" />
            <el-option label="在线" value="online" />
            <el-option label="离线" value="offline" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" :icon="Search" @click="handleSearch">搜索</el-button>
          <el-button :icon="Refresh" @click="handleReset">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <p class="quality-help">平台 TCP 巡检反映服务器侧可达性，实际延迟请在本地试连。近期可用要求最近 24 小时至少 3 次有效巡检、覆盖率 ≥ 80%、可达率 ≥ 90%，且最近两轮间隔内有成功记录，当前无连续失败。</p>
    <!-- 节点列表 -->
    <el-card shadow="never" class="list-card">
      <div v-loading="loading">
        <div v-if="list.length === 0 && !loading" class="empty-state">
          <el-empty description="暂无公共节点" />
        </div>

        <div v-else class="node-grid">
          <div
            v-for="node in list"
            :key="node.id"
            class="node-card"
            @click="goToDetail(node.id)"
          >
            <div class="node-card__header">
              <span class="node-card__name">{{ node.name }}</span>
              <div class="node-card__tags">
                <el-tag :type="tagType(node.tag)" size="small" effect="dark">
                  {{ tagLabel(node.tag) }}
                </el-tag>
                <el-tag v-if="!['disabled','new','stale'].includes(node.quality?.state)" :type="statusType(node.status)" size="small">
                  {{ statusLabel(node.status) }}
                </el-tag>
              </div>
            </div>
            <QualityPanel :quality="node.quality" />
            <div class="node-card__body">
              <div class="node-card__row">
                <el-icon><Location /></el-icon>
                <span>{{ node.region || node.country || '未知区域' }}</span>
              </div>
              <div v-if="node.server_addr" class="node-card__row">
                <el-icon color="#409eff"><Link /></el-icon>
                <span class="node-card__addr">{{ node.server_addr }}:{{ node.server_port }}</span>
              </div>
              <div v-if="node.has_token" class="node-card__row">
                <el-icon color="#e6a23c"><Key /></el-icon>
                <span class="node-card__token" :title="node.token">Token：{{ node.token }}</span>
              </div>
              <div class="node-card__row">
                <el-icon><DataLine /></el-icon>
                <span>代理数：{{ node.proxy_count ?? '-' }}</span>
              </div>
              <div class="node-card__row">
                <el-icon color="#67c23a"><CircleCheck /></el-icon>
                <span>入站：{{ formatBytes(node.traffic_in) }}</span>
              </div>
              <div class="node-card__row">
                <el-icon color="#e6a23c"><Promotion /></el-icon>
                <span>出站：{{ formatBytes(node.traffic_out) }}</span>
              </div>
              <div v-if="node.vhost_http_port || node.vhost_https_port" class="node-card__row">
                <el-icon color="#409eff"><Link /></el-icon>
                <span>
                  vhost HTTP：{{ node.vhost_http_port || '未启用' }}
                  ｜ HTTPS：{{ node.vhost_https_port || '未启用' }}
                </span>
              </div>
            </div>
            <div v-if="node.description" class="node-card__desc">
              {{ node.description }}
            </div>
            <div class="node-card__footer">
              <el-tag v-if="node.is_free" type="success" size="small" effect="plain">免费</el-tag>
              <el-tag v-else type="warning" size="small" effect="plain">付费</el-tag>
              <span v-if="node.bandwidth_limit" class="node-card__bw">
                带宽：{{ node.bandwidth_limit }}
              </span>
            </div>
          </div>
        </div>

        <!-- 分页 -->
        <div v-if="total > 0" class="pagination-wrapper">
          <el-pagination
            v-model:current-page="query.page as number"
            :page-size="query.page_size as number"
            :total="total"
            layout="total, prev, pager, next"
            @current-change="handlePageChange"
          />
        </div>
      </div>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.site-hero {
  background: #fff;
  border: 1px solid #e4e7ed;
  border-radius: 8px;
  padding: 24px;
  margin-bottom: 20px;

  &__title {
    margin: 0;
    font-size: 24px;
    font-weight: 700;
    color: #303133;
  }

  &__desc {
    margin: 8px 0 0;
    font-size: 14px;
    color: #606266;
    line-height: 1.6;
  }
}

.stats-row {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 16px;
  margin-bottom: 20px;
}

.stat-card {
  &__inner {
    display: flex;
    align-items: center;
    gap: 16px;
  }

  &__icon {
    font-size: 36px;
  }

  &__content {
    display: flex;
    flex-direction: column;
  }

  &__value {
    font-size: 28px;
    font-weight: 700;
    color: #303133;
    line-height: 1.2;
  }

  &__label {
    font-size: 13px;
    color: #909399;
    margin-top: 2px;
  }
}

.featured-section {
  background: linear-gradient(135deg, #fff8f0 0%, #fff 100%);
  border: 1px solid #ffe4c4;
  border-radius: 8px;
  padding: 20px;
  margin-bottom: 20px;

  &__header {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 16px;
  }

  &__title {
    font-size: 18px;
    font-weight: 700;
    color: #303133;
  }
}

.featured-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
  gap: 16px;
}

.featured-card {
  border: 1px solid #ffe4c4;
  border-radius: 8px;
  padding: 16px;
  background: #fff;
  display: flex;
  flex-direction: column;
  gap: 10px;
  transition: all 0.2s;

  &:hover {
    border-color: #ff9500;
    box-shadow: 0 4px 12px rgba(255, 149, 0, 0.14);
    transform: translateY(-2px);
  }

  &__header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
  }

  &__name {
    font-size: 16px;
    font-weight: 600;
    color: #303133;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__tags {
    display: flex;
    gap: 4px;
    flex-shrink: 0;
  }

  &__body {
    display: flex;
    flex-direction: column;
    gap: 6px;
    font-size: 13px;
    color: #606266;
  }

  &__row {
    display: flex;
    align-items: center;
    gap: 6px;
  }

  &__row--muted {
    color: #909399;
  }

  &__addr {
    font-family: monospace;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__token {
    font-family: monospace;
    font-size: 12px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    max-width: 200px;
  }

  &__stats {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 8px;
    padding: 10px 12px;
    background: #f7f8fa;
    border-radius: 6px;
  }

  &__stat {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 2px;
  }

  &__stat-label {
    font-size: 12px;
    color: #909399;
  }

  &__stat-value {
    font-size: 16px;
    font-weight: 600;
    color: #303133;
  }

  &__desc {
    font-size: 13px;
    color: #909399;
    line-height: 1.5;
    overflow: hidden;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    border-top: 1px dashed #ebeef5;
    padding-top: 8px;
  }

  &__footer {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    color: #909399;
  }

  &__bw {
    color: #909399;
  }

  &__dashboard {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 8px 12px;
    border-radius: 6px;
    background: linear-gradient(135deg, #e6f4ff 0%, #f0f9ff 100%);
    border: 1px solid #bae0ff;
    font-size: 14px;
    font-weight: 600;
    color: #1677ff;
    text-decoration: none;
    transition: all 0.2s;

    &:hover {
      background: linear-gradient(135deg, #bae0ff 0%, #e6f4ff 100%);
      border-color: #1677ff;
      box-shadow: 0 2px 8px rgba(22, 119, 255, 0.18);
    }

    .el-icon {
      font-size: 16px;
    }
  }
}

.quality-help{font-size:13px;line-height:1.65;color:var(--el-text-color-regular);margin:10px 0 16px}
.filter-card {
  margin-bottom: 20px;
}

.list-card {
  min-height: 400px;
}

.empty-state {
  padding: 60px 0;
}

.node-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
  gap: 16px;
}

.node-card {
  border: 1px solid #e4e7ed;
  border-radius: 8px;
  padding: 16px;
  cursor: pointer;
  transition: all 0.2s;
  background: #fff;
  display: flex;
  flex-direction: column;
  gap: 10px;

  &:hover {
    border-color: #409eff;
    box-shadow: 0 4px 12px rgba(64, 158, 255, 0.12);
    transform: translateY(-2px);
  }

  &__header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
  }

  &__name {
    font-size: 16px;
    font-weight: 600;
    color: #303133;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__tags {
    display: flex;
    gap: 4px;
    flex-shrink: 0;
  }

  &__body {
    display: flex;
    flex-direction: column;
    gap: 6px;
    font-size: 13px;
    color: #606266;
  }

  &__row {
    display: flex;
    align-items: center;
    gap: 6px;
  }

  &__addr {
    font-family: monospace;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__token {
    font-family: monospace;
    font-size: 12px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    max-width: 200px;
  }

  &__desc {
    font-size: 13px;
    color: #909399;
    line-height: 1.5;
    overflow: hidden;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    border-top: 1px dashed #ebeef5;
    padding-top: 8px;
  }

  &__footer {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    color: #909399;
  }

  &__bw {
    color: #909399;
  }
}

.pagination-wrapper {
  margin-top: 24px;
  display: flex;
  justify-content: center;
}

@media (max-width: 768px) {
  .stats-row {
    grid-template-columns: 1fr;
  }

  .featured-grid {
    grid-template-columns: 1fr;
  }

  .node-grid {
    grid-template-columns: 1fr;
  }
}
</style>
