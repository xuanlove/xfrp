<script setup lang="ts">
// 公共节点列表
import { onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Plus, Refresh, Search, CopyDocument } from '@element-plus/icons-vue'
import { listPublicNodes, deletePublicNode, checkAllPublicNodes } from '@/api/publicNode'
import { useAuthStore } from '@/stores/auth'
import { countryRegions } from '@/data/regions'
import { formatBytes, formatDateTime } from '@/utils/format'
import type { AuditStatus, PublicNode } from '@/types'

const router = useRouter()
const mine = ref(useRoute().query.mine === '1')
const checking = ref(false)
async function checkAll() {
  if (checking.value) return
  checking.value = true
  try {
    const result = await checkAllPublicNodes()
    if (result.job_id) await router.push('/jobs?id=' + result.job_id)
    else ElMessage.info('暂无已审核的公共节点')
  } finally { checking.value = false }
}
const auth = useAuthStore()

const list = ref<PublicNode[]>([])
const total = ref(0)
const loading = ref(false)

const query = reactive({
  page: 1,
  pageSize: 20,
  keyword: '',
  tag: '' as '' | 'official' | 'public',
  audit_status: '' as AuditStatus | '',
  status: '' as '' | 'online' | 'offline' | 'unknown',
  region: '',
})

const tagOptions = [
  { label: '官方', value: 'official' as const },
  { label: '公共', value: 'public' as const },
]

const auditStatusOptions: { label: string; value: AuditStatus }[] = [
  { label: '待审核', value: 'pending' },
  { label: '已通过', value: 'approved' },
  { label: '已拒绝', value: 'rejected' },
]

const statusOptions = [
  { label: '在线', value: 'online' as const },
  { label: '离线', value: 'offline' as const },
  { label: '未知', value: 'unknown' as const },
]

// 区域（省/州）选项：合并所有国家的省州，去重
const regionOptions: { label: string; value: string }[] = countryRegions
  .flatMap((c) => c.provinces)
  .filter((name, i, arr) => arr.indexOf(name) === i)
  .map((name) => ({ label: name, value: name }))

// 审核状态映射
const auditStatusMap: Record<AuditStatus, { type: 'warning' | 'success' | 'danger'; label: string }> = {
  pending: { type: 'warning', label: '待审核' },
  approved: { type: 'success', label: '已通过' },
  rejected: { type: 'danger', label: '已拒绝' },
}

// 在线状态映射
const onlineStatusMap: Record<string, { type: 'success' | 'danger' | 'info'; label: string }> = {
  online: { type: 'success', label: '在线' },
  offline: { type: 'danger', label: '离线' },
  unknown: { type: 'info', label: '未知' },
}

async function loadList() {
  loading.value = true
  try {
    const params: any = { page: query.page, pageSize: query.pageSize }
    if (mine.value) params.mine = 1
    if (query.keyword) params.keyword = query.keyword
    if (query.tag) params.tag = query.tag
    if (query.audit_status) params.audit_status = query.audit_status
    if (query.status) params.status = query.status
    if (query.region) params.region = query.region
    const resp = await listPublicNodes(params)
    list.value = resp.items || []
    total.value = resp.total || 0
  } catch (e: any) {
    ElMessage.error(e.message || '加载公共节点列表失败')
  } finally {
    loading.value = false
  }
}

function handleSearch() {
  query.page = 1
  loadList()
}

function handleReset() {
  query.keyword = ''
  query.tag = ''
  query.audit_status = ''
  query.status = ''
  query.region = ''
  query.page = 1
  loadList()
}

function handlePageChange(p: number) {
  query.page = p
  loadList()
}

function handleSizeChange(s: number) {
  query.pageSize = s
  query.page = 1
  loadList()
}

// 一键复制服务器配置信息（地址:端口）
async function handleCopyServer(row: PublicNode, e: Event) {
  e.stopPropagation()
  const text = `${row.server_addr}:${row.server_port}`
  try {
    await navigator.clipboard.writeText(text)
    ElMessage.success(`已复制：${text}`)
  } catch {
    ElMessage.error('复制失败，请手动选择文本复制')
  }
}

async function handleDelete(row: PublicNode) {
  try {
    await ElMessageBox.confirm(
      `确定要删除公共节点 "${row.name}" 吗？`,
      '危险操作',
      { type: 'warning' }
    )
  } catch {
    return
  }
  try {
    await deletePublicNode(row.id)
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
            placeholder="名称/地址"
            clearable
            style="width: 180px"
            @keyup.enter="handleSearch"
          />
        </el-form-item>
        <el-form-item label="标签">
          <el-select v-model="query.tag" placeholder="全部" clearable style="width: 120px">
            <el-option v-for="o in tagOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="审核状态">
          <el-select v-model="query.audit_status" placeholder="全部" clearable style="width: 140px">
            <el-option
              v-for="o in auditStatusOptions"
              :key="o.value"
              :label="o.label"
              :value="o.value"
            />
          </el-select>
        </el-form-item>
        <el-form-item label="状态">
          <el-select v-model="query.status" placeholder="全部" clearable style="width: 120px">
            <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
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
        <span class="card-title">公共节点列表</span>
        <el-checkbox v-model="mine" @change="handleSearch">只看我的提交</el-checkbox>
        <el-button v-if="auth.canManageAllPublicNodes" :loading="checking" @click="checkAll">巡检已审核节点</el-button>
        <!-- 提交/新建入口：所有登录用户均可提交（非管理员提交进入待审核） -->
        <el-button
          type="primary"
          :icon="Plus"
          @click="router.push('/public-nodes/create')"
        >
          新建节点
        </el-button>
      </div>
      <el-table :data="list" v-loading="loading" border stripe style="width: 100%">
        <el-table-column label="名称" min-width="160" show-overflow-tooltip>
          <template #default="{ row }">
            <span>{{ row.name }}</span>
            <el-tag type="warning" size="small" v-if="row.review_pending">第 {{ row.review_seq }} 版待审</el-tag>
            <el-tag
              v-if="auth.user && row.submitter_id === auth.user.id"
              type="success"
              size="small"
              effect="plain"
              style="margin-left: 6px"
            >
              我的
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="标签" width="90">
          <template #default="{ row }">
            <el-tag :type="row.tag === 'official' ? 'danger' : 'primary'" size="small" effect="dark">
              {{ row.tag === 'official' ? '官方' : '公共' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="版本" width="90">
          <template #default="{ row }">
            <el-tag :type="row.frp_type === 'xfrp' ? 'success' : 'info'" size="small">
              {{ row.frp_type === 'xfrp' ? 'XFrp' : 'frp' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="region" label="区域" width="100">
          <template #default="{ row }">{{ row.region || '-' }}</template>
        </el-table-column>
        <el-table-column label="在线状态" width="100">
          <template #default="{ row }">
            <el-tag :type="onlineStatusMap[row.status]?.type || 'info'" size="small">
              {{ onlineStatusMap[row.status]?.label || row.status }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="地址" min-width="160">
          <template #default="{ row }">
            {{ row.server_addr ? row.server_addr + ':' + row.server_port : '未公开' }}
          </template>
        </el-table-column>
        <el-table-column label="代理数" width="90">
          <template #default="{ row }">{{ row.proxy_count ?? '-' }}</template>
        </el-table-column>
        <el-table-column label="流量(入/出)" width="160">
          <template #default="{ row }">
            <span>{{ formatBytes(row.traffic_in) }} / {{ formatBytes(row.traffic_out) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="免费" width="70">
          <template #default="{ row }">
            <el-tag :type="row.is_free ? 'success' : 'info'" size="small">
              {{ row.is_free ? '是' : '否' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="审核状态" width="100">
          <template #default="{ row }">
            <el-tag :type="auditStatusMap[row.audit_status as AuditStatus]?.type" size="small">
              {{ auditStatusMap[row.audit_status as AuditStatus]?.label || row.audit_status }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="创建时间" width="160">
          <template #default="{ row }">{{ formatDateTime(row.create_time) }}</template>
        </el-table-column>
        <el-table-column label="操作" width="340" fixed="right">
          <template #default="{ row }">
            <!-- 详情：所有登录用户均可查看任意公共节点 -->
            <el-button
              text
              type="primary"
              size="small"
              @click="router.push(`/public-nodes/${row.id}`)"
            >
              详情
            </el-button>
            <el-button
              text
              type="primary"
              size="small"
              v-if="row.server_addr"
              :icon="CopyDocument"
              @click="(e: Event) => handleCopyServer(row, e)"
            >
              复制
            </el-button>
            <el-button
              v-if="auth.canManagePublicNode(row.submitter_id) && row.frp_type === 'xfrp'"
              text
              type="primary"
              size="small"
              @click="router.push(`/public-nodes/${row.id}/config`)"
            >
              配置
            </el-button>
            <el-button
              v-if="auth.canManagePublicNode(row.submitter_id)"
              text
              type="primary"
              size="small"
              @click="router.push('/public-nodes/' + row.id + (auth.canManageAllPublicNodes ? '/edit' : ''))"
            >
              {{ auth.canManageAllPublicNodes ? '编辑' : '修订记录' }}
            </el-button>
            <el-button
              v-if="auth.canManagePublicNode(row.submitter_id)"
              text
              type="danger"
              size="small"
              @click="handleDelete(row)"
            >
              删除
            </el-button>
          </template>
        </el-table-column>
      </el-table>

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
</style>
