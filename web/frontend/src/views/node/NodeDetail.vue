<script setup lang="ts">
// 节点详情
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import VChart from 'vue-echarts'
import { use } from 'echarts/core'
import { CanvasRenderer } from 'echarts/renderers'
import { LineChart } from 'echarts/charts'
import {
  TitleComponent,
  TooltipComponent,
  LegendComponent,
  GridComponent,
  DataZoomComponent,
} from 'echarts/components'
import { ArrowLeft, Edit, CopyDocument, Key } from '@element-plus/icons-vue'
import { getNode, refreshNodeToken, getNodeServerInfo, getNodeClients, getNodeProxies, getNodeStats } from '@/api/node'
import { getNodeConfigHistory } from '@/api/nodeConfig'
import { useAuthStore } from '@/stores/auth'
import NodeStatusTag from '@/components/NodeStatusTag.vue'
import NodeHealthCheck from '@/components/NodeHealthCheck.vue'
import ConfigDeploymentStatus from '@/components/ConfigDeploymentStatus.vue'
import NodeTagBadge from '@/components/NodeTagBadge.vue'
import { formatBytes, formatDateTime, formatNumber } from '@/utils/format'
import type { ConfigHistory, Node, NodeClient, NodeProxy, NodeStat, ServerInfo, TimeRange } from '@/types'

// 注册 ECharts 模块
use([CanvasRenderer, LineChart, TitleComponent, TooltipComponent, LegendComponent, GridComponent, DataZoomComponent])

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()

const nodeId = computed(() => Number(route.params.id))
const node = ref<Node | null>(null)
const loading = ref(false)
const activeTab = ref('overview')

// 服务端信息
const serverInfo = ref<ServerInfo | null>(null)
const serverInfoLoading = ref(false)

// 客户端列表
const clients = ref<NodeClient[]>([])
const clientsTotal = ref(0)
const clientsLoading = ref(false)

// 代理列表
const proxies = ref<NodeProxy[]>([])
const proxiesTotal = ref(0)
const proxiesLoading = ref(false)

// 统计数据
const stats = ref<NodeStat[]>([])
const statsLoading = ref(false)
const timeRange = ref<TimeRange>('24h')

// 配置历史
const configHistory = ref<ConfigHistory[]>([])
const configHistoryLoading = ref(false)
const configHistoryError = ref('')
const statusRefresh = ref(0)
const rollingBack = ref(false)

// 加载节点详情
async function loadNode() {
  loading.value = true
  try {
    node.value = await getNode(nodeId.value)
  } catch (e: any) {
    ElMessage.error(e.message || '加载节点失败')
  } finally {
    loading.value = false
  }
}

// 加载服务端信息
async function loadServerInfo() {
  serverInfoLoading.value = true
  try {
    serverInfo.value = await getNodeServerInfo(nodeId.value)
  } catch (e: any) {
    // 服务端信息可能拉取失败，不弹错误
  } finally {
    serverInfoLoading.value = false
  }
}

// 加载客户端
async function loadClients() {
  clientsLoading.value = true
  try {
    const resp = await getNodeClients(nodeId.value, { page: 1, pageSize: 100 })
    clients.value = resp.items || []
    clientsTotal.value = resp.total || 0
  } catch (e: any) {
    // 静默
  } finally {
    clientsLoading.value = false
  }
}

// 加载代理
async function loadProxies() {
  proxiesLoading.value = true
  try {
    const resp = await getNodeProxies(nodeId.value, { page: 1, pageSize: 100 })
    proxies.value = resp.items || []
    proxiesTotal.value = resp.total || 0
  } catch (e: any) {
    // 静默
  } finally {
    proxiesLoading.value = false
  }
}

// 加载统计
async function loadStats() {
  statsLoading.value = true
  try {
    stats.value = await getNodeStats(nodeId.value, timeRange.value)
  } catch (e: any) {
    // 静默
  } finally {
    statsLoading.value = false
  }
}

// 加载配置历史
async function loadConfigHistory() {
  configHistoryLoading.value = true
  configHistoryError.value = ''
  try {
    const resp = await getNodeConfigHistory(nodeId.value, { page: 1, pageSize: 20 })
    configHistory.value = resp.items || []
  } catch (e) {
    configHistoryError.value = e instanceof Error ? e.message : '加载配置历史失败'
  } finally {
    configHistoryLoading.value = false
  }
}

// 流量折线图配置
const trafficChartOption = computed(() => {
  const times = stats.value.map((s) => formatDateTime(s.snapshot_at))
  return {
    tooltip: { trigger: 'axis' },
    legend: { data: ['入站流量', '出站流量'] },
    grid: { left: 50, right: 30, top: 40, bottom: 60 },
    xAxis: { type: 'category', data: times, axisLabel: { rotate: 30 } },
    yAxis: {
      type: 'value',
      axisLabel: { formatter: (v: number) => formatBytes(v, 1) },
    },
    dataZoom: [{ type: 'inside' }, { type: 'slider' }],
    series: [
      {
        name: '入站流量',
        type: 'line',
        smooth: true,
        data: stats.value.map((s) => s.total_traffic_in || 0),
        itemStyle: { color: '#409eff' },
      },
      {
        name: '出站流量',
        type: 'line',
        smooth: true,
        data: stats.value.map((s) => s.total_traffic_out || 0),
        itemStyle: { color: '#67c23a' },
      },
    ],
  }
})

// 连接数折线图配置
const connsChartOption = computed(() => {
  const times = stats.value.map((s) => formatDateTime(s.snapshot_at))
  return {
    tooltip: { trigger: 'axis' },
    legend: { data: ['当前连接', '客户端数'] },
    grid: { left: 50, right: 30, top: 40, bottom: 60 },
    xAxis: { type: 'category', data: times, axisLabel: { rotate: 30 } },
    yAxis: { type: 'value' },
    dataZoom: [{ type: 'inside' }, { type: 'slider' }],
    series: [
      {
        name: '当前连接',
        type: 'line',
        smooth: true,
        data: stats.value.map((s) => s.cur_conns || 0),
        itemStyle: { color: '#e6a23c' },
      },
      {
        name: '客户端数',
        type: 'line',
        smooth: true,
        data: stats.value.map((s) => s.client_counts || 0),
        itemStyle: { color: '#f56c6c' },
      },
    ],
  }
})

function refreshAfterCheck() {
  void loadNode()
  statusRefresh.value++
  if (activeTab.value === 'overview') void loadServerInfo()
}

// 手动刷新 Dashboard Token
async function handleRefreshToken() {
  try {
    await ElMessageBox.confirm(
      `确定要立即刷新节点 "${node.value?.name}" 的 Dashboard Token 吗？\n新 Token 将在 frps 下次心跳时自动热加载，旧 Token 在一个刷新周期内仍有效（宽限期）。`,
      '刷新 Dashboard Token',
      { type: 'warning' },
    )
  } catch {
    return
  }
  try {
    const result = await refreshNodeToken(nodeId.value)
    ElMessage.success(`Token 刷新成功（${result.old_token_len} → ${result.new_token_len} 位），frps 将在下次心跳时自动加载`)
    loadNode()
  } catch (e: any) {
    ElMessage.error(e.message || '刷新 Token 失败')
  }
}

// 复制一键安装命令
async function copyInstall() {
  const cmd = node.value?.install_command
  if (!cmd) return
  try {
    await navigator.clipboard.writeText(cmd)
    ElMessage.success('已复制安装命令')
  } catch {
    ElMessage.error('复制失败，请手动复制')
  }
}

// 时间范围切换
function handleTimeRangeChange() {
  loadStats()
}

// 标签页切换
function handleTabChange(name: string | number) {
  const n = String(name)
  if (n === 'overview' && !serverInfo.value) loadServerInfo()
  else if (n === 'clients' && clients.value.length === 0) loadClients()
  else if (n === 'proxies' && proxies.value.length === 0) loadProxies()
  else if (n === 'stats' && stats.value.length === 0) loadStats()
  else if (n === 'config' && configHistory.value.length === 0) loadConfigHistory()
}

// 回滚配置
async function handleRollback(version: number) {
  try {
    await ElMessageBox.confirm(
      `确定要回滚到版本 v${version} 吗？`,
      '配置回滚',
      { type: 'warning' }
    )
  } catch {
    return
  }
  rollingBack.value = true
  try {
    const { rollbackNodeConfig } = await import('@/api/nodeConfig')
    const result = await rollbackNodeConfig(nodeId.value, version)
    if (result.apply_status === 'pending') {
      ElMessage.info(result.restart_error || '回滚配置已保存，等待节点重启确认')
    } else {
      ElMessage.success('回滚成功')
    }
    void loadNode()
  } catch (e: any) {
    ElMessage.error(e.message || '回滚失败')
  } finally {
    rollingBack.value = false
    statusRefresh.value++
    void loadConfigHistory()
  }
}

onMounted(() => {
  loadNode()
  loadServerInfo()
})
</script>

<template>
  <div class="app-container" v-loading="loading">
    <!-- 顶部 -->
    <div class="detail-header mb-16">
      <el-button :icon="ArrowLeft" @click="router.push('/nodes')">返回</el-button>
      <span class="detail-title">{{ node?.name || '节点详情' }}</span>
      <NodeStatusTag
        v-if="node"
        :status="node.status"
        :status-text="node.status_text"
      />
      <NodeTagBadge
        v-if="node"
        :tag="node.tag"
        :tag-text="node.tag_text"
      />
      <div class="flex-grow" />
      <el-button v-if="auth.canManageNodes" :icon="Edit" @click="router.push(`/nodes/${nodeId}/edit`)">编辑</el-button>
      <el-button v-if="auth.canManageNodes" :icon="Key" @click="handleRefreshToken">刷新 Token</el-button>
      <NodeHealthCheck v-if="auth.canManageNodes && node" :key="nodeId" :node-id="nodeId"
        :has-dashboard="Boolean(node.api_base_url)" @checked="refreshAfterCheck" />
    </div>

    <el-card v-if="node && auth.canManageNodes" shadow="never" class="mb-16">
      <template #header>
        <div class="flex-between">
          <b>接入检查</b>
          <el-button link type="primary" @click="router.push('/jobs?scope=node&node_id=' + nodeId)">相关巡检 →</el-button>
        </div>
      </template>
      <el-descriptions :column="2" border>
        <el-descriptions-item label="节点上报">
          <el-tag v-if="node.heartbeat_stale" type="warning">心跳已过期</el-tag>
          {{ node.last_heartbeat_at ? '最近心跳 ' + formatDateTime(node.last_heartbeat_at) : '等待首次心跳，请核对上报地址和节点 ID' }}
        </el-descriptions-item>
        <el-descriptions-item label="管理端回访">
          <template v-if="node.last_probe">
            TCP {{ node.last_probe.tcp ? '可达' : '未连通' }} · Dashboard {{ node.last_probe.api ? '可达' : '未确认' }}
            <br>{{ node.last_probe.detail || '已确认 frp 服务' }}
            · {{ new Date(node.last_probe.at * 1000).toLocaleString() }}
          </template>
          <span v-else>尚无记录，请点击「立即检测」</span>
        </el-descriptions-item>
        <el-descriptions-item label="配置版本">
          平台 v{{ node.config_version }} · 节点保存 {{ node.reported_versions?.saved || '未上报' }}
          · 运行 {{ node.reported_versions?.applied || '未上报' }}
          <el-tag v-if="(node.reported_versions?.saved || 0) > (node.reported_versions?.applied || 0)" type="warning">已保存，待生效</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="业务隧道">未验证 · 需用客户端实际收发</el-descriptions-item>
      </el-descriptions>
    </el-card>
    <el-card shadow="never">
      <el-tabs v-model="activeTab" @tab-change="handleTabChange">
        <!-- 概览 -->
        <el-tab-pane label="概览" name="overview">
          <div v-loading="serverInfoLoading">
            <el-descriptions
              v-if="serverInfo"
              :column="3"
              border
              title="frps 服务端信息"
            >
              <el-descriptions-item label="版本">
                {{ serverInfo.version || '-' }}
              </el-descriptions-item>
              <el-descriptions-item label="绑定地址">
                {{ serverInfo.bindAddr || '-' }}
              </el-descriptions-item>
              <el-descriptions-item label="绑定端口">
                {{ serverInfo.bindPort ?? '-' }}
              </el-descriptions-item>
              <el-descriptions-item label="vhost HTTP 端口">
                {{ serverInfo.vhostHTTPPort ?? '-' }}
              </el-descriptions-item>
              <el-descriptions-item label="vhost HTTPS 端口">
                {{ serverInfo.vhostHTTPSPort ?? '-' }}
              </el-descriptions-item>
              <el-descriptions-item label="TCPMUX 端口">
                {{ serverInfo.tcpmuxHTTPConnectPort ?? '-' }}
              </el-descriptions-item>
              <el-descriptions-item label="TCP Mux">
                {{ serverInfo.tcpMux ? '启用' : '未启用' }}
              </el-descriptions-item>
              <el-descriptions-item label="当前连接数">
                {{ formatNumber(serverInfo.curConns) }}
              </el-descriptions-item>
              <el-descriptions-item label="客户端数">
                {{ formatNumber(serverInfo.clientCounts) }}
              </el-descriptions-item>
              <el-descriptions-item label="总入站流量">
                {{ formatBytes(serverInfo.totalTrafficIn) }}
              </el-descriptions-item>
              <el-descriptions-item label="总出站流量">
                {{ formatBytes(serverInfo.totalTrafficOut) }}
              </el-descriptions-item>
              <el-descriptions-item label="子域名">
                {{ serverInfo.subDomainHost || '-' }}
              </el-descriptions-item>
            </el-descriptions>

            <!-- 代理类型统计 -->
            <el-card
              v-if="serverInfo?.proxyTypeCount"
              shadow="never"
              class="mt-16"
            >
              <template #header>代理类型统计</template>
              <el-tag
                v-for="(count, type) in serverInfo.proxyTypeCount"
                :key="type"
                class="proxy-type-tag"
              >
                {{ type }}: {{ count }}
              </el-tag>
            </el-card>

            <!-- 节点基本信息 -->
            <el-descriptions
              v-if="node"
              :column="3"
              border
              class="mt-16"
              title="节点信息"
            >
              <el-descriptions-item label="ID">{{ node.id }}</el-descriptions-item>
              <el-descriptions-item label="区域">{{ node.region || '-' }}</el-descriptions-item>
              <el-descriptions-item label="国家">{{ node.country || '-' }}</el-descriptions-item>
              <el-descriptions-item label="服务器地址">
                {{ node.server_addr }}:{{ node.server_port }}
              </el-descriptions-item>
              <el-descriptions-item label="API 地址">
                {{ node.api_base_url || '-' }}
              </el-descriptions-item>
              <el-descriptions-item label="API 用户">
                {{ node.api_user || '-' }}
              </el-descriptions-item>
              <el-descriptions-item label="frps 版本">
                {{ node.frps_version || '-' }}
              </el-descriptions-item>
              <el-descriptions-item label="平台保存版本">
                v{{ node.config_version }}
              </el-descriptions-item>
              <el-descriptions-item label="是否免费">
                <el-tag :type="node.is_free ? 'success' : 'info'" size="small">
                  {{ node.is_free ? '免费' : '付费' }}
                </el-tag>
              </el-descriptions-item>
              <el-descriptions-item label="带宽限制">
                {{ node.bandwidth_limit || '-' }}
              </el-descriptions-item>
              <el-descriptions-item label="最后心跳">
                {{ formatDateTime(node.last_heartbeat_at) }}
              </el-descriptions-item>
              <el-descriptions-item label="最后检测">
                {{ formatDateTime(node.last_check_at) }}
              </el-descriptions-item>
              <el-descriptions-item label="描述" :span="3">
                {{ node.description || '-' }}
              </el-descriptions-item>
            </el-descriptions>

            <!-- 一键安装脚本 -->
            <el-card v-if="node?.install_command" shadow="never" class="mt-16">
              <template #header>
                <div class="install-header">
                  <span>一键安装脚本</span>
                  <el-button link type="primary" :icon="CopyDocument" @click="copyInstall">
                    复制命令
                  </el-button>
                </div>
              </template>
              <pre class="install-command">{{ node.install_command }}</pre>
              <div class="install-tip">
                在节点服务器上以 root 用户执行上述命令，将自动下载并配置 xfrps、安装为 systemd 服务，并向本平台注册心跳。
              </div>
            </el-card>
          </div>
        </el-tab-pane>

        <!-- 客户端 -->
        <el-tab-pane :label="`客户端 (${clientsTotal})`" name="clients">
          <el-table
            :data="clients"
            v-loading="clientsLoading"
            border
            stripe
            size="small"
          >
            <el-table-column prop="id" label="ID" min-width="160" show-overflow-tooltip />
            <el-table-column prop="user" label="用户" width="120" />
            <el-table-column prop="ip" label="IP" width="140" />
            <el-table-column prop="version" label="版本" width="100" />
            <el-table-column prop="proxy_count" label="代理数" width="80" />
            <el-table-column label="状态" width="100">
              <template #default="{ row }">
                <el-tag :type="row.online ? 'success' : 'info'" size="small">
                  {{ row.online ? '在线' : '离线' }}
                </el-tag>
              </template>
            </el-table-column>
            <el-table-column prop="heartbeat" label="最后心跳" min-width="160">
              <template #default="{ row }">
                {{ formatDateTime(row.heartbeat) }}
              </template>
            </el-table-column>
          </el-table>
        </el-tab-pane>

        <!-- 代理 -->
        <el-tab-pane :label="`代理 (${proxiesTotal})`" name="proxies">
          <el-table
            :data="proxies"
            v-loading="proxiesLoading"
            border
            stripe
            size="small"
          >
            <el-table-column prop="name" label="名称" min-width="160" show-overflow-tooltip />
            <el-table-column prop="type" label="类型" width="100" />
            <el-table-column prop="status" label="状态" width="100" />
            <el-table-column prop="client_ip" label="客户端 IP" width="140" />
            <el-table-column prop="remote_addr" label="远程地址" min-width="160" />
            <el-table-column label="入站流量" width="120">
              <template #default="{ row }">
                {{ formatBytes(row.traffic_in) }}
              </template>
            </el-table-column>
            <el-table-column label="出站流量" width="120">
              <template #default="{ row }">
                {{ formatBytes(row.traffic_out) }}
              </template>
            </el-table-column>
          </el-table>
        </el-tab-pane>

        <!-- 统计 -->
        <el-tab-pane label="统计" name="stats">
          <div class="flex-between mb-16">
            <span>历史统计图表</span>
            <el-radio-group v-model="timeRange" @change="handleTimeRangeChange">
              <el-radio-button value="1h">最近 1 小时</el-radio-button>
              <el-radio-button value="24h">最近 24 小时</el-radio-button>
              <el-radio-button value="7d">最近 7 天</el-radio-button>
              <el-radio-button value="30d">最近 30 天</el-radio-button>
            </el-radio-group>
          </div>
          <div v-loading="statsLoading">
            <el-card shadow="never" class="mb-16">
              <template #header>流量统计</template>
              <v-chart
                v-if="stats.length"
                :option="trafficChartOption"
                autoresize
                style="height: 320px"
              />
              <el-empty v-else description="暂无数据" />
            </el-card>
            <el-card shadow="never">
              <template #header>连接数统计</template>
              <v-chart
                v-if="stats.length"
                :option="connsChartOption"
                autoresize
                style="height: 320px"
              />
              <el-empty v-else description="暂无数据" />
            </el-card>
          </div>
        </el-tab-pane>

        <!-- 配置（仅可管理节点的角色可见，避免 viewer 读取历史触发 403） -->
        <el-tab-pane v-if="auth.canManageNodes" label="配置" name="config">
          <ConfigDeploymentStatus
            :node-id="nodeId" :active="activeTab === 'config'" :refresh-key="statusRefresh"
            @settled="loadConfigHistory"
          />
          <div class="flex-between mb-16">
            <el-button
              v-if="auth.canManageNodes"
              type="primary"
              :icon="Edit"
              @click="router.push(`/nodes/${nodeId}/config`)"
            >
              编辑配置
            </el-button>
          </div>
          <el-card shadow="never">
            <template #header>
              <div class="flex-between">
                <span>配置历史</span>
                <el-button size="small" :loading="configHistoryLoading" @click="loadConfigHistory">刷新历史</el-button>
              </div>
            </template>
            <el-alert v-if="configHistoryError" type="error" :title="configHistoryError" :closable="false" show-icon />
            <el-table
              :data="configHistory"
              v-loading="configHistoryLoading"
              border
              size="small"
            >
              <el-table-column prop="version" label="版本" width="80">
                <template #default="{ row }">v{{ row.version }}</template>
              </el-table-column>
              <el-table-column prop="operator_name" label="操作人" width="120" />
              <el-table-column label="时间" width="160">
                <template #default="{ row }">
                  {{ formatDateTime(row.create_time) }}
                </template>
              </el-table-column>
              <el-table-column label="状态" min-width="120">
                <template #default="{ row }">
                  {{ row.version === 1 ? '初始配置' : ({
                    applied: '已生效', pending: '待确认', failed: '失败', rolled_back: '已回滚',
                  }[row.apply_status as ConfigHistory['apply_status']] ?? '未知') }}
                </template>
              </el-table-column>
              <el-table-column label="操作" width="100" fixed="right">
                <template #default="{ row }">
                  <el-button
                    v-if="auth.hasRole(['superadmin', 'admin']) && ['applied', 'rolled_back'].includes(row.apply_status)"
                    :disabled="rollingBack"
                    text
                    type="primary"
                    size="small"
                    @click="handleRollback(row.version)"
                  >
                    回滚
                  </el-button>
                </template>
              </el-table-column>
            </el-table>
          </el-card>
        </el-tab-pane>
      </el-tabs>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.detail-header {
  display: flex;
  align-items: center;
  gap: 8px;
}

.detail-title {
  font-size: 18px;
  font-weight: 600;
  margin: 0 8px;
}

.flex-grow {
  flex: 1;
}

.proxy-type-tag {
  margin: 4px 8px 4px 0;
}

.install-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-weight: 600;
}

.install-command {
  margin: 0;
  padding: 14px 16px;
  background: #1e1e1e;
  color: #d4d4d4;
  border-radius: 6px;
  font-family: 'SFMono-Regular', Consolas, monospace;
  font-size: 13px;
  line-height: 1.7;
  overflow-x: auto;
  white-space: pre-wrap;
  word-break: break-all;
}

.install-tip {
  margin-top: 10px;
  font-size: 12px;
  color: #909399;
  line-height: 1.6;
}
</style>
