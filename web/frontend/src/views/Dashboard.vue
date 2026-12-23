<script setup lang="ts">
// 仪表盘首页
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import VChart from 'vue-echarts'
import { use } from 'echarts/core'
import { CanvasRenderer } from 'echarts/renderers'
import { PieChart } from 'echarts/charts'
import { TitleComponent, TooltipComponent, LegendComponent } from 'echarts/components'
import { Monitor, Share, Document } from '@element-plus/icons-vue'
import StatCard from '@/components/StatCard.vue'
import { useAuthStore } from '@/stores/auth'
import { listNodes, getUptimeSummary } from '@/api/node'
import { listPublicNodes } from '@/api/publicNode'
import { listAuditLogs } from '@/api/auditLog'
import { listJobs } from '@/api/job'
import { formatDateTime } from '@/utils/format'
import type { AuditLog, NodeStatus, NodeTag } from '@/types'

// 注册 ECharts 模块
use([CanvasRenderer, PieChart, TitleComponent, TooltipComponent, LegendComponent])

const router = useRouter()
const auth = useAuthStore()

// 审计日志查看权限（superadmin/admin）：viewer/operator 不拉取、不渲染审计区块
const canViewAudit = computed(() => auth.canViewAuditLogs)
const canViewJobs = computed(() => auth.hasRole(['superadmin', 'admin', 'operator']))

// 加载状态
const loading = ref(false)

// 数据
const auditLogs = ref<AuditLog[]>([])
const todayAuditCount = ref(0)
const jobStats = ref<Record<string, number> | null>(null)

// 统计数字（直接使用接口返回的 total，避免拉全量数据）
const totalNodes = ref(0)
const onlineNodes = ref(0)
const totalPublicNodes = ref(0)

// 节点标签统计
const nodesByTag = ref<{ official: number; public: number; private: number }>({
  official: 0,
  public: 0,
  private: 0,
})

// 24h 平均可用率（无监控数据时显示 '-'）
const averageUptime = ref<string | number>('-')
const averageUptimeColor = computed(() => {
  const v = parseFloat(String(averageUptime.value))
  if (isNaN(v)) return '#909399'
  if (v >= 99) return '#67c23a'
  if (v >= 90) return '#e6a23c'
  return '#f56c6c'
})

// 节点状态分布
const nodesByStatus = ref<{ healthy: number; degraded: number; down: number; unknown: number }>({
  healthy: 0,
  degraded: 0,
  down: 0,
  unknown: 0,
})

// 饼图配置
const pieOption = computed(() => ({
  tooltip: { trigger: 'item' },
  legend: {
    orient: 'vertical',
    left: 'left',
  },
  series: [
    {
      name: '节点状态',
      type: 'pie',
      radius: ['40%', '70%'],
      avoidLabelOverlap: false,
      label: { show: true, formatter: '{b}: {c}' },
      data: [
        { value: nodesByStatus.value.healthy, name: '健康', itemStyle: { color: '#67c23a' } },
        { value: nodesByStatus.value.degraded, name: '降级', itemStyle: { color: '#e6a23c' } },
        { value: nodesByStatus.value.down, name: '离线', itemStyle: { color: '#f56c6c' } },
        { value: nodesByStatus.value.unknown, name: '未知', itemStyle: { color: '#909399' } },
      ],
    },
  ],
}))

// 加载数据
async function loadData() {
  loading.value = true
  try {
    const statusList: NodeStatus[] = ['healthy', 'degraded', 'down', 'unknown']
    const tagList: NodeTag[] = ['official', 'public', 'private']

    // 并发拉取统计数据：节点总数/公共节点/可用率/状态与标签分布
    // 对所有登录用户开放（viewer 亦可查看），不依赖审计权限
    const [nodeResp, pubResp, statusResps, tagResps, uptimeResp, jobs] = await Promise.all([
      // 节点总数（取第一页，用 total 做统计）
      listNodes({ page: 1, pageSize: 20 }),
      // 公共节点总数
      listPublicNodes({ page: 1, pageSize: 1 }),
      // 各状态节点数
      Promise.all(statusList.map((status) => listNodes({ page: 1, pageSize: 1, status }))),
      // 各标签节点数
      Promise.all(tagList.map((tag) => listNodes({ page: 1, pageSize: 1, tag }))),
      // 24h 可用率总览
      getUptimeSummary('24h').catch(() => null),
      canViewJobs.value ? listJobs({ page: 1, pageSize: 1 }).catch(() => null) : null,
    ])
    jobStats.value = jobs?.stats ?? null

    if (uptimeResp && uptimeResp.average_uptime !== null) {
      averageUptime.value = uptimeResp.average_uptime.toFixed(1) + '%'
    }

    totalNodes.value = nodeResp.total || 0
    totalPublicNodes.value = pubResp.total || 0

    statusList.forEach((status, idx) => {
      nodesByStatus.value[status] = statusResps[idx]?.total || 0
    })
    // 在线节点数 = 健康节点数
    onlineNodes.value = nodesByStatus.value.healthy

    tagList.forEach((tag, idx) => {
      nodesByTag.value[tag] = tagResps[idx]?.total || 0
    })

    // 审计日志仅对 superadmin/admin 拉取；viewer/operator 不请求该接口，
    // 避免 403 中断整个仪表盘，也符合「无权限不展示审计信息」的诉求。
    if (canViewAudit.value) {
      const logResp = await listAuditLogs({ page: 1, pageSize: 10 })
      auditLogs.value = logResp.items || []
      todayAuditCount.value = logResp.total || 0
    }
  } catch (e: any) {
    ElMessage.error(e.message || '加载仪表盘数据失败')
  } finally {
    loading.value = false
  }
}

// 跳转节点详情
function goNodeDetail(id: number) {
  router.push(`/nodes/${id}`)
}

onMounted(loadData)
</script>

<template>
  <div class="dashboard" v-loading="loading">
    <div v-if="canViewJobs" class="flex-between mb-16">
      <el-button plain type="primary" @click="router.push('/operations')">检查系统运行状态</el-button>
      <el-button text type="primary" @click="router.push('/jobs')">打开任务中心 →</el-button>
    </div>
    <!-- 统计卡片 -->
    <el-row :gutter="16" class="stat-row">
      <el-col :xs="24" :sm="12" :md="6">
        <StatCard
          title="节点总数"
          :value="totalNodes"
          :icon="Monitor"
          color="#409eff"
          :subtitle="`官方 ${nodesByTag.official} / 公共 ${nodesByTag.public} / 私有 ${nodesByTag.private}`"
        />
      </el-col>
      <el-col :xs="24" :sm="12" :md="6">
        <StatCard
          title="在线节点"
          :value="onlineNodes"
          :icon="Monitor"
          color="#67c23a"
          subtitle="状态为健康"
        />
      </el-col>
      <el-col :xs="24" :sm="12" :md="6">
        <StatCard
          title="24h 平均可用率"
          :value="averageUptime"
          :icon="Monitor"
          :color="averageUptimeColor"
          subtitle="基于监控快照统计"
        />
      </el-col>
      <el-col :xs="24" :sm="12" :md="6">
        <StatCard
          title="公共节点"
          :value="totalPublicNodes"
          :icon="Share"
          color="#e6a23c"
          subtitle="已发布的公共节点"
        />
      </el-col>
      <!-- 今日审计日志：仅 superadmin/admin 可见 -->
      <el-col v-if="canViewAudit" :xs="24" :sm="12" :md="6">
        <StatCard
          title="今日审计日志"
          :value="todayAuditCount"
          :icon="Document"
          color="#f56c6c"
          subtitle="今日操作记录数"
        />
      </el-col>
      <el-col v-if="canViewJobs" :xs="24" :sm="12" :md="6">
        <StatCard
          style="cursor: pointer" @click="router.push('/jobs?status=pending')"
          title="待执行任务"
          :value="jobStats?.pending ?? '—'"
          :icon="Document"
          :color="jobStats?.lease_expired ? '#e6a23c' : '#409eff'"
          :subtitle="jobStats ? '处理中 ' + (jobStats.processing ?? 0) + ' / 租约超期 ' + (jobStats.lease_expired ?? '—') : '暂无队列数据'"
        />
      </el-col>
    </el-row>

    <!-- 图表 + 审计日志 -->
    <el-row :gutter="16" class="mt-16">
      <el-col :xs="24" :md="canViewAudit ? 10 : 24">
        <el-card shadow="hover">
          <template #header>
            <span>节点状态分布</span>
          </template>
          <div class="chart-container">
            <v-chart :option="pieOption" autoresize style="height: 320px" />
          </div>
        </el-card>
      </el-col>
      <!-- 最近审计日志：仅 superadmin/admin 可见 -->
      <el-col v-if="canViewAudit" :xs="24" :md="14">
        <el-card shadow="hover">
          <template #header>
            <div class="flex-between">
              <span>最近审计日志</span>
              <el-button text type="primary" @click="router.push('/audit-logs')">
                查看全部
              </el-button>
            </div>
          </template>
          <el-table :data="auditLogs" size="small" stripe>
            <el-table-column label="时间" width="160">
              <template #default="{ row }">
                {{ formatDateTime(row.create_time) }}
              </template>
            </el-table-column>
            <el-table-column prop="user_name" label="用户" width="100" />
            <el-table-column prop="category" label="类别" width="100" />
            <el-table-column prop="action" label="操作" width="100" />
            <el-table-column prop="description" label="描述" show-overflow-tooltip />
          </el-table>
        </el-card>
      </el-col>
    </el-row>
  </div>
</template>

<style scoped lang="scss">
.stat-row {
  margin-bottom: 0;
}

.chart-container {
  min-height: 320px;
}
</style>
