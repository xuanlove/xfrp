<script setup lang="ts">
// 邀请码管理
// 功能：
//   1. 批量生成邀请码（数量/有效期/备注）
//   2. 列表查询（状态/关键字筛选）
//   3. 删除（未使用/已过期的邀请码）
//   4. 清理已过期的邀请码
//   5. 复制邀请码
import { onMounted, reactive, ref } from 'vue'
import { Plus, Refresh, Search, Delete, CopyDocument, Brush } from '@element-plus/icons-vue'
import {
  listInviteCodes,
  batchGenerateInviteCodes,
  deleteInviteCode,
  cleanupInviteCodes,
  type InviteCodeListQuery,
} from '@/api/inviteCode'
import { formatDateTime } from '@/utils/format'
import type { InviteCode, InviteCodeStatus } from '@/types'

const list = ref<InviteCode[]>([])
const total = ref(0)
const loading = ref(false)

const query = reactive<InviteCodeListQuery>({
  page: 1,
  pageSize: 20,
  status: undefined,
  keyword: '',
})

const statusOptions: { label: string; value: InviteCodeStatus; type: 'success' | 'info' | 'warning' }[] = [
  { label: '未使用', value: 'unused', type: 'success' },
  { label: '已使用', value: 'used', type: 'info' },
  { label: '已过期', value: 'expired', type: 'warning' },
]

const statusMap: Record<InviteCodeStatus, { type: 'success' | 'info' | 'warning'; label: string }> = {
  unused: { type: 'success', label: '未使用' },
  used: { type: 'info', label: '已使用' },
  expired: { type: 'warning', label: '已过期' },
}

// 批量生成对话框
const batchDialogVisible = ref(false)
const batchForm = reactive({
  count: 10,
  ttl: 0,
  ttlUnit: 'day' as 'day' | 'hour' | 'permanent',
  remark: '',
})
const batchLoading = ref(false)
const batchResult = ref<string[]>([])

// 加载列表
async function loadList() {
  loading.value = true
  try {
    const params: InviteCodeListQuery = { page: query.page, pageSize: query.pageSize }
    if (query.status) params.status = query.status
    if (query.keyword) params.keyword = query.keyword
    const resp = await listInviteCodes(params)
    list.value = resp.items || []
    total.value = resp.total || 0
  } catch (e: any) {
    ElMessage.error(e.message || '加载邀请码列表失败')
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
  query.status = undefined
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

// 打开批量生成对话框
function openBatchDialog() {
  batchForm.count = 10
  batchForm.ttl = 7
  batchForm.ttlUnit = 'day'
  batchForm.remark = ''
  batchResult.value = []
  batchDialogVisible.value = true
}

// 提交批量生成
async function handleBatch() {
  if (batchForm.count < 1 || batchForm.count > 500) {
    ElMessage.warning('数量须在 1-500 之间')
    return
  }
  // 计算秒数
  let ttl = 0
  if (batchForm.ttlUnit === 'day') {
    ttl = batchForm.ttl * 86400
  } else if (batchForm.ttlUnit === 'hour') {
    ttl = batchForm.ttl * 3600
  } else {
    ttl = 0 // 永久
  }
  if (ttl < 0) {
    ElMessage.warning('有效期不合法')
    return
  }

  batchLoading.value = true
  try {
    const r = await batchGenerateInviteCodes({
      count: batchForm.count,
      ttl,
      remark: batchForm.remark || undefined,
    })
    batchResult.value = r.codes
    ElMessage.success(`成功生成 ${r.count} 个邀请码`)
    loadList()
  } catch (e: any) {
    ElMessage.error(e.message || '生成失败')
  } finally {
    batchLoading.value = false
  }
}

// 删除
async function handleDelete(row: InviteCode) {
  try {
    await ElMessageBox.confirm(
      `确定要删除邀请码 "${row.code}" 吗？`,
      '危险操作',
      { type: 'warning' }
    )
  } catch {
    return
  }
  try {
    await deleteInviteCode(row.id)
    ElMessage.success('删除成功')
    loadList()
  } catch (e: any) {
    ElMessage.error(e.message || '删除失败')
  }
}

// 清理过期
async function handleCleanup() {
  try {
    await ElMessageBox.confirm(
      '将所有已过期且未使用的邀请码标记为"已过期"状态，确定继续？',
      '清理过期邀请码',
      { type: 'info' }
    )
  } catch {
    return
  }
  try {
    const r = await cleanupInviteCodes()
    ElMessage.success(`已更新 ${r.updated} 条`)
    loadList()
  } catch (e: any) {
    ElMessage.error(e.message || '清理失败')
  }
}

// 复制到剪贴板
async function copyCode(code: string) {
  try {
    await navigator.clipboard.writeText(code)
    ElMessage.success('已复制：' + code)
  } catch (e) {
    ElMessage.error('复制失败')
  }
}

// 复制全部结果
async function copyAllResult() {
  if (batchResult.value.length === 0) return
  try {
    await navigator.clipboard.writeText(batchResult.value.join('\n'))
    ElMessage.success('已复制全部邀请码')
  } catch (e) {
    ElMessage.error('复制失败')
  }
}

onMounted(loadList)
</script>

<template>
  <div class="app-container">
    <!-- 筛选栏 -->
    <el-card shadow="never" class="mb-16">
      <el-form :inline="true" :model="query" @submit.prevent="handleSearch">
        <el-form-item label="状态">
          <el-select v-model="query.status" placeholder="全部" clearable style="width: 140px">
            <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="关键词">
          <el-input
            v-model="query.keyword as string"
            placeholder="邀请码/备注/创建者"
            clearable
            style="width: 200px"
            @keyup.enter="handleSearch"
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
        <span class="card-title">邀请码列表</span>
        <div>
          <el-button :icon="Brush" @click="handleCleanup">清理过期</el-button>
          <el-button type="primary" :icon="Plus" @click="openBatchDialog">批量生成</el-button>
        </div>
      </div>
      <el-table :data="list" v-loading="loading" border stripe style="width: 100%">
        <el-table-column prop="id" label="ID" width="60" />
        <el-table-column label="邀请码" min-width="180">
          <template #default="{ row }">
            <span class="code-text">{{ row.code }}</span>
            <el-button :icon="CopyDocument" link size="small" @click="copyCode(row.code)" />
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="statusMap[row.status as InviteCodeStatus]?.type" size="small">
              {{ statusMap[row.status as InviteCodeStatus]?.label || row.status }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="created_name" label="创建者" width="120" />
        <el-table-column label="使用者" width="100">
          <template #default="{ row }">{{ row.used_by ?? '-' }}</template>
        </el-table-column>
        <el-table-column label="过期时间" width="160">
          <template #default="{ row }">{{ row.expires_at ? formatDateTime(row.expires_at) : '永久' }}</template>
        </el-table-column>
        <el-table-column label="使用时间" width="160">
          <template #default="{ row }">{{ formatDateTime(row.used_at) }}</template>
        </el-table-column>
        <el-table-column label="备注" min-width="140" show-overflow-tooltip>
          <template #default="{ row }">{{ row.remark || '-' }}</template>
        </el-table-column>
        <el-table-column label="创建时间" width="160">
          <template #default="{ row }">{{ formatDateTime(row.create_time) }}</template>
        </el-table-column>
        <el-table-column label="操作" width="100" fixed="right">
          <template #default="{ row }">
            <el-button
              v-if="row.status !== 'used'"
              text
              type="danger"
              size="small"
              :icon="Delete"
              @click="handleDelete(row)"
            >
              删除
            </el-button>
            <span v-else class="text-muted">-</span>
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

    <!-- 批量生成对话框 -->
    <el-dialog
      v-model="batchDialogVisible"
      title="批量生成邀请码"
      width="560px"
      :close-on-click-modal="false"
    >
      <el-form :model="batchForm" label-width="100px">
        <el-form-item label="数量">
          <el-input-number v-model="batchForm.count" :min="1" :max="500" />
          <span class="form-tip">1-500 之间</span>
        </el-form-item>
        <el-form-item label="有效期">
          <el-radio-group v-model="batchForm.ttlUnit">
            <el-radio value="permanent">永久</el-radio>
            <el-radio value="day">按天</el-radio>
            <el-radio value="hour">按小时</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item v-if="batchForm.ttlUnit !== 'permanent'" label="时长">
          <el-input-number v-model="batchForm.ttl" :min="1" :max="365" />
          <span class="form-tip">
            {{ batchForm.ttlUnit === 'day' ? '天' : '小时' }}
          </span>
        </el-form-item>
        <el-form-item label="备注">
          <el-input
            v-model="batchForm.remark"
            placeholder="选填，如：2026 年 8 月活动"
            maxlength="100"
            show-word-limit
          />
        </el-form-item>
      </el-form>

      <!-- 生成结果 -->
      <div v-if="batchResult.length > 0" class="batch-result">
        <div class="result-header">
          <span>生成结果（{{ batchResult.length }} 条）</span>
          <el-button :icon="CopyDocument" size="small" @click="copyAllResult">复制全部</el-button>
        </div>
        <div class="result-list">
          <div v-for="code in batchResult" :key="code" class="result-item">
            <code>{{ code }}</code>
            <el-button :icon="CopyDocument" link size="small" @click="copyCode(code)" />
          </div>
        </div>
      </div>

      <template #footer>
        <el-button @click="batchDialogVisible = false">关闭</el-button>
        <el-button type="primary" :loading="batchLoading" @click="handleBatch">生成</el-button>
      </template>
    </el-dialog>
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

.code-text {
  font-family: 'Courier New', monospace;
  font-weight: 600;
  letter-spacing: 1px;
  margin-right: 4px;
}

.form-tip {
  margin-left: 8px;
  color: #909399;
  font-size: 12px;
}

.text-muted {
  color: #c0c4cc;
}

.batch-result {
  margin-top: 16px;
  border-top: 1px solid #ebeef5;
  padding-top: 12px;

  .result-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 8px;
    font-weight: 600;
  }

  .result-list {
    max-height: 240px;
    overflow-y: auto;
    border: 1px solid #ebeef5;
    border-radius: 4px;
    padding: 8px;
  }

  .result-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 4px 8px;

    &:hover {
      background: #f5f7fa;
    }

    code {
      font-family: 'Courier New', monospace;
      font-size: 13px;
    }
  }
}
</style>
