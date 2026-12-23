<script setup lang="ts">
// 审计日志
import { onMounted, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import { Refresh, Search } from '@element-plus/icons-vue'
import { listAuditLogs, type AuditLogListQuery } from '@/api/auditLog'
import { formatDateTime } from '@/utils/format'
import type { AuditLog } from '@/types'

const list = ref<AuditLog[]>([])
const total = ref(0)
const loading = ref(false)

const route = useRoute()
const query = reactive<AuditLogListQuery>({
  page: 1,
  pageSize: 20,
  category: '',
  action: '',
  user_id: undefined,
  target_type: String(route.query.target_type || ''),
  target_id: String(route.query.target_id || ''),
  date_from: '',
  date_to: '',
})

// 日期范围（el-date-picker 双向绑定）
const dateRange = ref<[string, string] | null>(null)

// 类别选项（按业务约定）
const categoryOptions = [
  { label: '认证', value: 'auth' },
  { label: '用户', value: 'user' },
  { label: '节点', value: 'node' },
  { label: '公共节点', value: 'public_node' },
  { label: '配置', value: 'config' },
  { label: '系统', value: 'system' },
]

// 状态映射
const logStatusMap: Record<string, { type: 'success' | 'danger'; label: string }> = {
  success: { type: 'success', label: '成功' },
  failed: { type: 'danger', label: '失败' },
}

async function loadList() {
  loading.value = true
  try {
    const params: AuditLogListQuery = { page: query.page, pageSize: query.pageSize }
    if (query.category) params.category = query.category
    if (query.action) params.action = query.action
    if (query.user_id) params.user_id = query.user_id
    if (query.target_type) params.target_type = query.target_type
    if (query.target_id) params.target_id = query.target_id
    if (dateRange.value && dateRange.value.length === 2) {
      params.date_from = dateRange.value[0]
      params.date_to = dateRange.value[1]
    }
    const resp = await listAuditLogs(params)
    list.value = resp.items || []
    total.value = resp.total || 0
  } catch (e: any) {
    ElMessage.error(e.message || '加载审计日志失败')
  } finally {
    loading.value = false
  }
}

function handleSearch() {
  query.page = 1
  loadList()
}

function handleReset() {
  query.category = ''
  query.action = ''
  query.user_id = undefined
  query.target_type = ''
  query.target_id = ''
  dateRange.value = null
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

onMounted(loadList)
</script>

<template>
  <div class="app-container">
    <!-- 筛选栏 -->
    <el-card shadow="never" class="mb-16">
      <el-form :inline="true" :model="query" @submit.prevent="handleSearch">
        <el-form-item label="类别">
          <el-select v-model="query.category" placeholder="全部" clearable style="width: 140px">
            <el-option v-for="o in categoryOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="操作">
          <el-input
            v-model="query.action as string"
            placeholder="如：login/create"
            clearable
            style="width: 140px"
          />
        </el-form-item>
        <el-form-item label="用户ID">
          <el-input
            v-model="query.user_id as any"
            type="number"
            placeholder="用户 ID"
            clearable
            style="width: 120px"
          />
        </el-form-item>
        <el-form-item label="目标类型">
          <el-input
            v-model="query.target_type as string"
            placeholder="如：node/user"
            clearable
            style="width: 140px"
          />
        </el-form-item>
        <el-form-item label="目标 ID">
          <el-input v-model="query.target_id" clearable style="width: 112px" />
        </el-form-item>
        <el-form-item label="日期范围">
          <el-date-picker
            v-model="dateRange"
            type="datetimerange"
            range-separator="至"
            start-placeholder="开始时间"
            end-placeholder="结束时间"
            value-format="YYYY-MM-DD HH:mm:ss"
            style="width: 360px"
          />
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
        <span class="card-title">审计日志</span>
      </div>
      <el-table :data="list" v-loading="loading" border stripe style="width: 100%">
        <el-table-column label="时间" width="160">
          <template #default="{ row }">{{ formatDateTime(row.create_time) }}</template>
        </el-table-column>
        <el-table-column prop="user_name" label="用户" width="120" />
        <el-table-column prop="category" label="类别" width="100" />
        <el-table-column prop="action" label="操作" width="120" />
        <el-table-column label="目标" min-width="160" show-overflow-tooltip>
          <template #default="{ row }">
            <span v-if="row.target_type">
              [{{ row.target_type }}]
              <span v-if="row.target_name">{{ row.target_name }}</span>
              <span v-else>#{{ row.target_id }}</span>
            </span>
            <span v-else>-</span>
          </template>
        </el-table-column>
        <el-table-column prop="description" label="描述" min-width="200" show-overflow-tooltip />
        <el-table-column label="状态" width="80">
          <template #default="{ row }">
            <el-tag :type="logStatusMap[row.status]?.type || 'info'" size="small">
              {{ logStatusMap[row.status]?.label || row.status }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="client_ip" label="IP" width="140">
          <template #default="{ row }">{{ row.client_ip || '-' }}</template>
        </el-table-column>
      </el-table>

      <div class="pagination-wrapper">
        <el-pagination
          v-model:current-page="query.page"
          v-model:page-size="query.pageSize"
          :total="total"
          :page-sizes="[20, 50, 100, 200]"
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
