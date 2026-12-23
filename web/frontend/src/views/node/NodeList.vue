<script setup lang="ts">
// 节点列表
import { onMounted, onUnmounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { Plus, Refresh, Search, CopyDocument, Monitor } from '@element-plus/icons-vue'
import { listNodes, deleteNode, checkNode, checkAllNodes, getUptimeSummary } from '@/api/node'
import { getJob } from '@/api/job'
import { useAuthStore } from '@/stores/auth'
import { countryRegions } from '@/data/regions'
import NodeStatusTag from '@/components/NodeStatusTag.vue'
import NodeTagBadge from '@/components/NodeTagBadge.vue'
import { formatDateTime } from '@/utils/format'
import type { Node, NodeStatus, NodeTag } from '@/types'

const router = useRouter()
const auth = useAuthStore()

// 列表数据
const list = ref<Node[]>([])
const total = ref(0)
const loading = ref(false)

// 可用率映射（node_id -> 24h 可用率百分比）
const uptimeMap = ref<Record<number, number | null>>({})
const checkingAll = ref(false)
const recentJob = ref<number>()
let timer: number | undefined
onUnmounted(() => window.clearInterval(timer))

// 筛选参数
const query = reactive({
  page: 1,
  pageSize: 20,
  keyword: '',
  tag: '' as NodeTag | '',
  status: '' as NodeStatus | '',
  region: '',
})

// 标签选项
const tagOptions: { label: string; value: NodeTag }[] = [
  { label: '官方', value: 'official' },
  { label: '公共', value: 'public' },
  { label: '私有', value: 'private' },
]

// 状态选项
const statusOptions: { label: string; value: NodeStatus }[] = [
  { label: '健康', value: 'healthy' },
  { label: '降级', value: 'degraded' },
  { label: '离线', value: 'down' },
  { label: '未知', value: 'unknown' },
]

// 区域（省/州）选项：合并所有国家的省州，去重
const regionOptions: { label: string; value: string }[] = countryRegions
  .flatMap((c) => c.provinces)
  .filter((name, i, arr) => arr.indexOf(name) === i)
  .map((name) => ({ label: name, value: name }))

// 加载列表（并发拉取 24h 可用率用于列表展示）
async function loadList() {
  loading.value = true
  try {
    const params: any = { page: query.page, pageSize: query.pageSize }
    if (query.keyword) params.keyword = query.keyword
    if (query.tag) params.tag = query.tag
    if (query.status) params.status = query.status
    if (query.region) params.region = query.region
    const [resp, uptimeResp] = await Promise.all([
      listNodes(params),
      getUptimeSummary('24h').catch(() => null),
    ])
    list.value = resp.items || []
    total.value = resp.total || 0

    if (uptimeResp) {
      const map: Record<number, number | null> = {}
      for (const n of uptimeResp.nodes || []) {
        map[n.node_id] = n.uptime_percent
      }
      uptimeMap.value = map
    }
  } catch (e: any) {
    ElMessage.error(e.message || '加载节点列表失败')
  } finally {
    loading.value = false
  }
}

// 可用率显示文本
function uptimeText(id: number): string {
  const v = uptimeMap.value[id]
  return v === null || v === undefined ? '-' : v.toFixed(1) + '%'
}

// 可用率标签颜色
function uptimeType(id: number): 'success' | 'warning' | 'danger' | 'info' {
  const v = uptimeMap.value[id]
  if (v === null || v === undefined) return 'info'
  if (v >= 99) return 'success'
  if (v >= 90) return 'warning'
  return 'danger'
}

// 搜索
function handleSearch() {
  query.page = 1
  loadList()
}

// 重置
function handleReset() {
  query.keyword = ''
  query.tag = ''
  query.status = ''
  query.region = ''
  query.page = 1
  loadList()
}

// 分页变化
function handlePageChange(p: number) {
  query.page = p
  loadList()
}

function handleSizeChange(s: number) {
  query.pageSize = s
  query.page = 1
  loadList()
}

// 行点击跳转详情
function handleRowClick(row: Node) {
  router.push(`/nodes/${row.id}`)
}

// 一键复制服务器配置信息（地址:端口）
async function handleCopyServer(row: Node, e: Event) {
  e.stopPropagation()
  const text = `${row.server_addr}:${row.server_port}`
  try {
    await navigator.clipboard.writeText(text)
    ElMessage.success(`已复制：${text}`)
  } catch {
    ElMessage.error('复制失败，请手动选择文本复制')
  }
}

// 触发节点检测
async function handleCheck(row: Node, e: Event) {
  e.stopPropagation()
  try {
    await ElMessageBox.confirm(`确定要检测节点 "${row.name}" 吗？`, '提示')
  } catch {
    return
  }
  try {
    await checkNode(row.id)
    ElMessage.success('检测已触发')
    loadList()
  } catch (e: any) {
    ElMessage.error(e.message || '检测失败')
  }
}

// 巡检全部节点（入队异步执行 + 轮询任务进度）
async function handleCheckAll() {
  try {
    await ElMessageBox.confirm(
      '将对全部节点入队执行健康巡检（TCP + Dashboard API），由后台队列执行，是否继续？',
      '巡检全部',
      { type: 'warning', confirmButtonText: '开始巡检', cancelButtonText: '取消' }
    )
  } catch {
    return
  }

  checkingAll.value = true
  try {
    const enq = await checkAllNodes()
    if (!enq.job_id) {
      ElMessage.info('暂无节点')
      checkingAll.value = false
      return
    }
    recentJob.value = enq.job_id
    ElMessage.success(`巡检任务已提交（${enq.total_nodes} 个节点），后台执行中`)
    // 轮询任务，完成后刷新列表
    timer = window.setInterval(async () => {
      try {
        const job = await getJob(enq.job_id!)
        if (job.status === 'completed' || job.status === 'failed') {
          clearInterval(timer)
          checkingAll.value = false
          if (job.status === 'completed') {
            const r: any = job.result
            if (r && typeof r.checked === 'number') {
              ElMessage.success(
                `巡检完成：检测 ${r.checked}，健康 ${r.healthy}，降级 ${r.degraded}，离线 ${r.down}`
              )
            } else if (r?.message) {
              ElMessage.warning(r.message)
            }
          } else {
            ElMessage.error('巡检任务失败：' + (job.error || '未知错误'))
          }
          loadList()
        }
      } catch {
        clearInterval(timer)
        checkingAll.value = false
      }
    }, 2000)
  } catch (e: any) {
    ElMessage.error(e.message || '巡检任务提交失败')
    checkingAll.value = false
  }
}

// 删除节点
async function handleDelete(row: Node, e: Event) {
  e.stopPropagation()
  try {
    await ElMessageBox.confirm(
      `确定要删除节点 "${row.name}" 吗？此操作不可恢复。`,
      '危险操作',
      { type: 'warning' }
    )
  } catch {
    return
  }
  try {
    await deleteNode(row.id)
    ElMessage.success('删除成功')
    loadList()
  } catch (e: any) {
    ElMessage.error(e.message || '删除失败')
  }
}

onMounted(loadList)
</script>

<template>
  <div class="app-container">
    <!-- 筛选栏 -->
    <el-card shadow="never" class="mb-16">
      <el-form :inline="true" :model="query" @submit.prevent="handleSearch">
        <el-form-item label="关键词">
          <el-input
            v-model="query.keyword"
            placeholder="名称/地址搜索"
            clearable
            style="width: 180px"
            @keyup.enter="handleSearch"
          />
        </el-form-item>
        <el-form-item label="标签">
          <el-select
            v-model="query.tag"
            placeholder="全部"
            clearable
            style="width: 120px"
          >
            <el-option
              v-for="o in tagOptions"
              :key="o.value"
              :label="o.label"
              :value="o.value"
            />
          </el-select>
        </el-form-item>
        <el-form-item label="状态">
          <el-select
            v-model="query.status"
            placeholder="全部"
            clearable
            style="width: 120px"
          >
            <el-option
              v-for="o in statusOptions"
              :key="o.value"
              :label="o.label"
              :value="o.value"
            />
          </el-select>
        </el-form-item>
        <el-form-item label="区域">
          <el-select
            v-model="query.region"
            placeholder="全部"
            clearable
            filterable
            style="width: 150px"
          >
            <el-option
              v-for="o in regionOptions"
              :key="o.value"
              :label="o.label"
              :value="o.value"
            />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" :icon="Search" @click="handleSearch">搜索</el-button>
          <el-button :icon="Refresh" @click="handleReset">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <!-- 列表 -->
    <el-card shadow="never">
      <div class="flex-between mb-16">
        <span class="card-title">节点列表</span>
        <div>
          <el-button
            v-if="auth.canManageNodes"
            :icon="Monitor"
            :loading="checkingAll"
            :disabled="checkingAll"
            class="mr-8"
            @click="handleCheckAll"
          >
            巡检全部
          </el-button>
          <el-button v-if="recentJob" text type="primary" @click="router.push('/jobs?id=' + recentJob)">
            跟踪任务 #{{ recentJob }}
          </el-button>
          <el-button
            v-if="auth.canManageNodes"
            type="primary"
            :icon="Plus"
            @click="router.push('/nodes/create')"
          >
            新建节点
          </el-button>
        </div>
      </div>
      <el-table
        :data="list"
        v-loading="loading"
        border
        stripe
        style="width: 100%"
        @row-click="handleRowClick"
        row-key="id"
      >
        <el-table-column prop="name" label="名称" min-width="140" show-overflow-tooltip>
          <template #default="{ row }">
            {{ row.name }}
            <el-tooltip
              v-if="row.has_admin_secret === false"
              content="未设置独立 Admin Secret：配置下发回退用 node_token 签名（双 Token 分离失效），请在编辑页补设"
              placement="top"
            >
              <el-tag type="danger" size="small" effect="plain" class="admin-secret-warn">
                双Token降级
              </el-tag>
            </el-tooltip>
          </template>
        </el-table-column>
        <el-table-column label="标签" width="90">
          <template #default="{ row }">
            <NodeTagBadge :tag="row.tag" :tag-text="row.tag_text" />
          </template>
        </el-table-column>
        <el-table-column label="公开" width="80">
          <template #default="{ row }">
            <el-tag v-if="row.is_public" type="warning" size="small" effect="dark">公开</el-tag>
            <el-tag v-else type="info" size="small" effect="plain">未公开</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="区域" width="100">
          <template #default="{ row }">
            {{ row.region || '-' }}
          </template>
        </el-table-column>
        <el-table-column label="状态" width="90">
          <template #default="{ row }">
            <NodeStatusTag :status="row.status" :status-text="row.status_text" />
          </template>
        </el-table-column>
        <el-table-column prop="frps_version" label="frps 版本" width="110">
          <template #default="{ row }">{{ row.frps_version || '-' }}</template>
        </el-table-column>
        <el-table-column label="24h 可用率" width="110">
          <template #default="{ row }">
            <el-tag :type="uptimeType(row.id)" size="small">{{ uptimeText(row.id) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="地址" min-width="160">
          <template #default="{ row }">
            {{ row.server_addr }}:{{ row.server_port }}
          </template>
        </el-table-column>
        <el-table-column label="最后心跳" width="160">
          <template #default="{ row }">
            {{ formatDateTime(row.last_heartbeat_at) }}
          </template>
        </el-table-column>
        <el-table-column label="操作" width="230" fixed="right">
          <template #default="{ row }">
            <el-button
              text
              type="primary"
              size="small"
              :icon="CopyDocument"
              @click="(e: Event) => handleCopyServer(row, e)"
            >
              复制
            </el-button>
            <el-button
              v-if="auth.canManageNodes"
              text
              type="primary"
              size="small"
              @click="(e: Event) => handleCheck(row, e)"
            >
              检测
            </el-button>
            <el-button text type="primary" size="small" @click.stop="router.push(`/nodes/${row.id}`)">
              详情
            </el-button>
            <el-button
              v-if="auth.canManageNodes"
              text
              type="danger"
              size="small"
              @click="(e: Event) => handleDelete(row, e)"
            >
              删除
            </el-button>
          </template>
        </el-table-column>
      </el-table>

      <!-- 分页 -->
      <div class="pagination-wrapper">
        <el-pagination
          v-model:current-page="query.page"
          v-model:page-size="query.pageSize"
          :total="total"
          :page-sizes="[10, 20, 50, 100]"
          layout="total, sizes, prev, pager, next, jumper"
          @current-change="handlePageChange"
          @size-change="handleSizeChange"
        />
      </div>
    </el-card>
  </div>
</template>

<style scoped lang="scss">
.card-title {
  font-size: 16px;
  font-weight: 600;
}

.pagination-wrapper {
  margin-top: 16px;
  display: flex;
  justify-content: flex-end;
}

:deep(.el-table__row) {
  cursor: pointer;
}

.admin-secret-warn {
  margin-left: 6px;
}
</style>
