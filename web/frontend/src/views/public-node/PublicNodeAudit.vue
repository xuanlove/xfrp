<script setup lang="ts">
import RevisionHistory from './RevisionHistory.vue'
const page = ref(1)
const total = ref(0)
// 社区提交审核
import { onMounted, onUnmounted, ref, computed } from 'vue'
import { useRouter } from 'vue-router'
import { Refresh } from '@element-plus/icons-vue'
import {
  getPendingPublicNodes,
  getPublicNode,
  approvePublicNode,
  rejectPublicNode,
  checkPublicNode,
  aiAuditPublicNode,
  aiAuditBatchPublicNodes,
} from '@/api/publicNode'
import { getJob } from '@/api/job'
import { useAuthStore } from '@/stores/auth'
import { formatDateTime } from '@/utils/format'
import type { AiAuditBatchResult, AiAuditResult, PublicNode } from '@/types'

const router = useRouter()
const auth = useAuthStore()
const list = ref<PublicNode[]>([])
const loading = ref(false)
const checkingMap = ref<Record<number, boolean>>({})
const aiAuditingMap = ref<Record<number, boolean>>({})

// 详情对话框
const detailVisible = ref(false)
const detailLoading = ref(false)
const detailNode = ref<PublicNode | null>(null)

// AI 审核结果对话框
const aiResultVisible = ref(false)
const aiResultLoading = ref(false)
const aiResult = ref<AiAuditResult | null>(null)
const aiResultNode = ref<PublicNode | null>(null)
const applyingAi = ref(false)

// 批量 AI 审核（异步任务化：入队 + 轮询进度）
const batchAuditing = ref(false)
const batchResultVisible = ref(false)
const batchResult = ref<AiAuditBatchResult | null>(null)
const batchPollTimer = ref<number | null>(null)

// 批量审核进度（已处理 / 总数）
const batchProgress = computed(() => {
  const r = batchResult.value
  if (!r || !r.total) return { processed: 0, total: 0, percent: 0 }
  const processed = (r.approved || 0) + (r.rejected || 0) + (r.skipped || 0) + (r.failed || 0)
  return {
    processed,
    total: r.total,
    percent: Math.min(100, Math.round((processed / r.total) * 100)),
  }
})

// 加载待审核列表
async function loadList() {
  loading.value = true
  try {
    const data = await getPendingPublicNodes({ page: page.value, pageSize: 20 })
    total.value = data.total
    list.value = Array.isArray(data?.items) ? data.items : []
  } catch (e: any) {
    ElMessage.error(e.message || '加载待审核列表失败')
  } finally {
    loading.value = false
  }
}

// 查看节点详情
async function handleViewDetail(row: PublicNode) {
  detailVisible.value = true
  detailLoading.value = true
  detailNode.value = null
  try {
    detailNode.value = await getPublicNode(row.id)
  } catch (e: any) {
    ElMessage.error(e.message || '加载详情失败')
    detailVisible.value = false
  } finally {
    detailLoading.value = false
  }
}

// 通过审核
async function handleApprove(row: PublicNode) {
  try {
    await ElMessageBox.confirm(
      `确认通过 "${row.name}" 的第 ${row.review_seq} 版？请先核对本次提交差异。`,
      '审核通过',
      { type: 'success' }
    )
  } catch {
    return
  }
  try {
    await approvePublicNode(row.id, row.review_seq)
    ElMessage.success('已通过审核')
    loadList()
  } catch (e: any) {
    ElMessage.error(e.message || '操作失败')
  }
}

// 拒绝审核
async function handleReject(row: PublicNode) {
  try {
    const { value } = await ElMessageBox.prompt(
      `请输入拒绝节点 "${row.name}" 的原因`,
      '审核拒绝',
      {
        confirmButtonText: '确定拒绝',
        cancelButtonText: '取消',
        inputType: 'textarea',
        inputPlaceholder: '请输入拒绝原因（必填）',
        inputValidator: (v: string) => !!v?.trim() || '请输入拒绝原因',
      }
    )
    await rejectPublicNode(row.id, row.review_seq, value.trim())
    ElMessage.success('已拒绝')
    loadList()
  } catch (e: any) {
    if (e === 'cancel' || e?.message === 'cancel') return
    ElMessage.error(e.message || '操作失败')
  }
}

// 检测连通性
async function handleCheck(row: PublicNode) {
  checkingMap.value[row.id] = true
  try {
    const result = await checkPublicNode(row.id)
    if (result.tcp) {
      ElMessage.success(`检测完成：TCP 可达，API ${result.api ? '正常' : '异常'}`)
    } else {
      ElMessage.warning('检测完成：TCP 不可达')
    }
  } catch (e: any) {
    ElMessage.error(e.message || '检测失败')
  } finally {
    checkingMap.value[row.id] = false
  }
}

// AI 审核
async function handleAiAudit(row: PublicNode) {
  aiAuditingMap.value[row.id] = true
  aiResultVisible.value = true
  aiResultLoading.value = true
  aiResult.value = null
  aiResultNode.value = row
  try {
    aiResult.value = await aiAuditPublicNode(row.id, row.review_seq)
  } catch (e: any) {
    ElMessage.error(e.message || 'AI 审核失败')
    aiResultVisible.value = false
  } finally {
    aiAuditingMap.value[row.id] = false
    aiResultLoading.value = false
  }
}

// 应用 AI 结论（自动通过/拒绝）
async function handleApplyAiResult() {
  if (!aiResultNode.value) return
  applyingAi.value = true
  try {
    const result = await aiAuditPublicNode(aiResultNode.value.id, aiResultNode.value.review_seq, true)
    aiResult.value = result
    if (result.applied) {
      ElMessage.success(result.new_status === 'approved' ? 'AI 自动审核通过' : 'AI 自动审核拒绝')
      loadList()
    } else {
      ElMessage.warning('AI 未给出明确结论，无法自动审核')
    }
  } catch (e: any) {
    ElMessage.error(e.message || '自动审核失败')
  } finally {
    applyingAi.value = false
  }
}

function riskType(level: string) {
  if (level === 'low') return 'success'
  if (level === 'high') return 'danger'
  return 'warning'
}

function riskLabel(level: string) {
  if (level === 'low') return '低'
  if (level === 'high') return '高'
  return '中'
}

// 批量 AI 审核（入队异步执行 + 轮询任务进度）
async function handleAiAuditBatch() {
  try {
    await ElMessageBox.confirm(
      '将对所有待审核节点入队执行 AI 自动审核，并按系统设置的策略自动通过/拒绝，是否继续？',
      '批量 AI 审核',
      { type: 'warning', confirmButtonText: '开始审核', cancelButtonText: '取消' }
    )
  } catch {
    return
  }

  batchAuditing.value = true
  batchResultVisible.value = true
  batchResult.value = null
  stopBatchPoll()
  try {
    const enq = await aiAuditBatchPublicNodes()
    if (!enq.job_id) {
      ElMessage.info('暂无待审核节点')
      batchResultVisible.value = false
      batchAuditing.value = false
      return
    }
    ElMessage.success(`批量审核任务已提交（${enq.total_pending} 条待审核），等待队列执行`)
    pollBatchJob(enq.job_id)
  } catch (e: any) {
    ElMessage.error(e.message || '批量审核任务提交失败')
    batchResultVisible.value = false
    batchAuditing.value = false
  }
}

// 轮询批量审核任务进度
function pollBatchJob(jobId: number) {
  batchPollTimer.value = window.setInterval(async () => {
    let job
    try {
      job = await getJob(jobId)
    } catch (e: any) {
      stopBatchPoll()
      batchAuditing.value = false
      ElMessage.error(e.message || '查询批量审核进度失败')
      return
    }

    // 任务运行中写入的实时进度 / 最终结果
    if (job.result && typeof (job.result as any).total === 'number') {
      batchResult.value = job.result as unknown as AiAuditBatchResult
    }

    if (job.status === 'completed') {
      stopBatchPoll()
      batchAuditing.value = false
      const r = batchResult.value
      if (r?.message) {
        ElMessage.warning(r.message)
      } else if (r) {
        ElMessage.success(
          `批量审核完成：通过 ${r.approved}，拒绝 ${r.rejected}，跳过 ${r.skipped}，失败 ${r.failed}`
        )
      }
      loadList()
    } else if (job.status === 'failed') {
      stopBatchPoll()
      batchAuditing.value = false
      ElMessage.error('批量审核任务失败：' + (job.error || '未知错误'))
      loadList()
    }
  }, 2000)
}

function stopBatchPoll() {
  if (batchPollTimer.value !== null) {
    clearInterval(batchPollTimer.value)
    batchPollTimer.value = null
  }
}

function batchStatusType(status: string) {
  if (status === 'approved') return 'success'
  if (status === 'rejected') return 'danger'
  if (status === 'failed') return 'warning'
  return 'info'
}

function batchStatusLabel(status: string) {
  if (status === 'approved') return '通过'
  if (status === 'rejected') return '拒绝'
  if (status === 'failed') return '失败'
  return '跳过'
}

onMounted(loadList)
onUnmounted(stopBatchPoll)
</script>

<template>
  <div class="app-container">
    <el-card shadow="never">
      <div class="flex-between mb-16">
        <span class="card-title">社区节点审核（{{ list.length }} 条待审核）</span>
        <div>
          <el-button
            v-if="auth.canAuditPublicNodes"
            type="warning"
            plain
            :loading="batchAuditing"
            @click="handleAiAuditBatch"
          >
            一键 AI 审核
          </el-button>
          <el-button :icon="Refresh" @click="loadList">刷新</el-button>
        </div>
      </div>
      <el-table :data="list" v-loading="loading" border stripe style="width: 100%">
        <el-table-column label="本次提交与原版差异" min-width="300">
          <template #default="{ row }"><RevisionHistory :node="row" compact /></template>
        </el-table-column>
        <el-table-column prop="name" label="名称" min-width="140" show-overflow-tooltip />
        <el-table-column prop="region" label="区域" width="100">
          <template #default="{ row }">{{ row.region || '-' }}</template>
        </el-table-column>
        <el-table-column label="地址" min-width="160">
          <template #default="{ row }">
            {{ row.server_addr }}:{{ row.server_port }}
          </template>
        </el-table-column>
        <el-table-column label="免费" width="70">
          <template #default="{ row }">
            <el-tag :type="row.is_free ? 'success' : 'info'" size="small">
              {{ row.is_free ? '是' : '否' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="bandwidth_limit" label="带宽" width="120">
          <template #default="{ row }">{{ row.bandwidth_limit || '-' }}</template>
        </el-table-column>
        <el-table-column prop="submitter_name" label="提交人" width="120">
          <template #default="{ row }">{{ row.submitter_name || '-' }}</template>
        </el-table-column>
        <el-table-column label="提交时间" width="160">
          <template #default="{ row }">{{ formatDateTime(row.create_time) }}</template>
        </el-table-column>
        <el-table-column label="描述" min-width="160" show-overflow-tooltip>
          <template #default="{ row }">{{ row.description || '-' }}</template>
        </el-table-column>
        <el-table-column label="操作" width="360" fixed="right">
          <template #default="{ row }">
            <el-button
              text
              type="info"
              size="small"
              @click="handleViewDetail(row)"
            >
              详情
            </el-button>
            <el-button
              v-if="auth.canAuditPublicNodes"
              text
              type="success"
              size="small"
              @click="handleApprove(row)"
            >
              通过
            </el-button>
            <el-button
              v-if="auth.canAuditPublicNodes"
              text
              type="danger"
              size="small"
              @click="handleReject(row)"
            >
              拒绝
            </el-button>
            <el-button
              v-if="auth.canAuditPublicNodes"
              text
              type="primary"
              size="small"
              :loading="checkingMap[row.id]"
              @click="handleCheck(row)"
            >
              检测
            </el-button>
            <el-button
              v-if="auth.canAuditPublicNodes"
              text
              type="warning"
              size="small"
              :loading="aiAuditingMap[row.id]"
              @click="handleAiAudit(row)"
            >
              AI 审核
            </el-button>
          </template>
        </el-table-column>
      </el-table>
    </el-card>

    <el-pagination v-if="total>20" v-model:current-page="page" :total="total" :page-size="20" @current-change="loadList" layout="prev, pager, next" />

    <!-- 节点详情对话框 -->
    <el-dialog
      v-model="detailVisible"
      title="节点详情"
      width="640px"
      destroy-on-close
    >
      <div v-loading="detailLoading">
        <template v-if="detailNode">
          <RevisionHistory :node="detailNode" />
          <el-descriptions :column="2" border>
            <el-descriptions-item label="节点名称">{{ detailNode.name }}</el-descriptions-item>
            <el-descriptions-item label="标签">
              {{ detailNode.tag === 'official' ? '官方' : '公共' }}
            </el-descriptions-item>
            <el-descriptions-item label="FRP 版本">
              <el-tag :type="detailNode.frp_type === 'xfrp' ? 'success' : 'info'" size="small">
                {{ detailNode.frp_type === 'xfrp' ? 'XFrp' : '官方 frp' }}
              </el-tag>
            </el-descriptions-item>
            <el-descriptions-item label="区域">{{ detailNode.region || '-' }}</el-descriptions-item>
            <el-descriptions-item label="国家/地区">{{ detailNode.country || '-' }}</el-descriptions-item>
            <el-descriptions-item label="服务器地址">
              {{ detailNode.server_addr }}:{{ detailNode.server_port }}
            </el-descriptions-item>
            <el-descriptions-item label="Dashboard URL">
              {{ detailNode.dashboard_url || '-' }}
            </el-descriptions-item>
            <el-descriptions-item label="是否免费">
              {{ detailNode.is_free ? '是' : '否' }}
            </el-descriptions-item>
            <el-descriptions-item label="带宽限制">
              {{ detailNode.bandwidth_limit || '-' }}
            </el-descriptions-item>
            <el-descriptions-item label="访问 Token">
              {{ detailNode.has_token ? '已配置' : '未配置' }}
            </el-descriptions-item>
            <el-descriptions-item label="提交者">{{ detailNode.submitter_name || '-' }}</el-descriptions-item>
            <el-descriptions-item label="联系方式">{{ detailNode.submitter_contact || '-' }}</el-descriptions-item>
            <el-descriptions-item label="邮箱">{{ detailNode.submitter_email || '-' }}</el-descriptions-item>
            <el-descriptions-item label="提交时间">{{ formatDateTime(detailNode.create_time) }}</el-descriptions-item>
          </el-descriptions>

          <template v-if="detailNode.frp_type === 'xfrp'">
            <el-divider content-position="left">XFrp 专属配置</el-divider>
            <el-descriptions :column="2" border>
              <el-descriptions-item label="API 基础 URL">
                {{ detailNode.api_base_url || '-' }}
              </el-descriptions-item>
              <el-descriptions-item label="API 用户名">
                {{ detailNode.api_user || '-' }}
              </el-descriptions-item>
              <el-descriptions-item label="API 密码">
                {{ detailNode.has_api_password ? '已配置' : '未配置' }}
              </el-descriptions-item>
              <el-descriptions-item label="节点令牌">
                {{ detailNode.has_node_token ? '已配置' : '未配置' }}
              </el-descriptions-item>
            </el-descriptions>
          </template>

          <el-divider content-position="left">描述</el-divider>
          <div class="detail-desc">{{ detailNode.description || '无描述' }}</div>
        </template>
      </div>
      <template #footer>
        <el-button @click="detailVisible = false">关闭</el-button>
      </template>
    </el-dialog>

    <!-- AI 审核结果对话框 -->
    <el-dialog
      v-model="aiResultVisible"
      :title="`AI 审核结果${aiResultNode ? ' - ' + aiResultNode.name : ''}`"
      width="640px"
      destroy-on-close
    >
      <div v-loading="aiResultLoading">
        <template v-if="aiResult">
          <el-alert
            v-if="!aiResult.enabled"
            type="info"
            :closable="false"
            show-icon
            :title="aiResult.message || 'AI 审核未开启'"
          />
          <el-alert
            v-else-if="aiResult.error"
            type="error"
            :closable="false"
            show-icon
            :title="aiResult.error"
          />
          <template v-else>
            <el-descriptions v-if="aiResult.verify" :column="2" border title="技术检测">
              <el-descriptions-item label="节点类型">
                {{ aiResult.verify.type === 'xfrp' ? 'XFrp' : 'frp 官方版' }}
              </el-descriptions-item>
              <el-descriptions-item label="地址端口">
                <el-tag :type="aiResult.verify.tcp.ok ? 'success' : 'danger'" size="small">
                  {{ aiResult.verify.tcp.ok ? '可达' : '不可达' }}
                </el-tag>
                <span v-if="aiResult.verify.tcp.ok" class="ml-8">{{ aiResult.verify.tcp.latency_ms }}ms</span>
              </el-descriptions-item>
              <template v-if="aiResult.verify.api">
                <el-descriptions-item label="API 调用">
                  <el-tag :type="aiResult.verify.api.ok ? 'success' : 'danger'" size="small">
                    {{ aiResult.verify.api.ok ? '正常' : '失败' }}
                  </el-tag>
                </el-descriptions-item>
                <el-descriptions-item label="API 详情">
                  {{ aiResult.verify.api.ok ? `响应 ${aiResult.verify.api.response_ms}ms` : (aiResult.verify.api.error || '未知错误') }}
                </el-descriptions-item>
              </template>
            </el-descriptions>

            <template v-if="aiResult.ai">
              <el-divider content-position="left">AI 结论</el-divider>
              <div class="ai-result-conclusion">
                <el-tag
                  :type="aiResult.ai.approve === true ? 'success' : aiResult.ai.approve === false ? 'danger' : 'info'"
                  size="large"
                >
                  {{ aiResult.ai.approve === true ? '建议通过' : aiResult.ai.approve === false ? '建议拒绝' : '无法判定' }}
                </el-tag>
                <el-tag
                  v-if="aiResult.applied"
                  type="success"
                  size="small"
                  class="ml-8"
                  effect="dark"
                >
                  {{ aiResult.new_status === 'approved' ? '已自动通过' : '已自动拒绝' }}
                </el-tag>
                <el-tag
                  v-else-if="aiResult.ai.risk_level"
                  :type="riskType(aiResult.ai.risk_level)"
                  size="small"
                  class="ml-8"
                >
                  风险：{{ riskLabel(aiResult.ai.risk_level) }}
                </el-tag>
              </div>
              <div class="ai-result-reason">{{ aiResult.ai.reason || '无' }}</div>
            </template>
          </template>
        </template>
      </div>
      <template #footer>
        <el-button
          v-if="aiResult && aiResult.ai && !aiResult.applied && aiResult.ai.approve !== null && aiResult.ai.approve !== undefined"
          :type="aiResult.ai.approve ? 'success' : 'danger'"
          :loading="applyingAi"
          @click="handleApplyAiResult"
        >
          {{ aiResult.ai.approve ? '自动通过' : '自动拒绝' }}
        </el-button>
        <el-button @click="aiResultVisible = false">关闭</el-button>
      </template>
    </el-dialog>

    <!-- 批量 AI 审核进度/结果对话框 -->
    <el-dialog
      v-model="batchResultVisible"
      title="批量 AI 审核"
      width="640px"
      destroy-on-close
      @close="stopBatchPoll"
    >
      <!-- 执行中：进度条 -->
      <template v-if="batchAuditing">
        <el-alert
          type="info"
          :closable="false"
          show-icon
          title="任务已提交，正在由后台队列执行，请勿关闭本窗口"
          class="mb-16"
        />
        <el-progress
          v-if="batchProgress.total > 0"
          :percentage="batchProgress.percent"
          :stroke-width="18"
          text-inside
          striped
          striped-flow
        />
        <div v-else class="batch-waiting" v-loading="true" element-loading-text="等待队列执行" />
      </template>

      <template v-if="batchResult">
        <el-descriptions :column="5" border class="mb-16">
          <el-descriptions-item label="总数">{{ batchResult.total }}</el-descriptions-item>
          <el-descriptions-item label="通过">{{ batchResult.approved }}</el-descriptions-item>
          <el-descriptions-item label="拒绝">{{ batchResult.rejected }}</el-descriptions-item>
          <el-descriptions-item label="跳过">{{ batchResult.skipped }}</el-descriptions-item>
          <el-descriptions-item label="失败">{{ batchResult.failed }}</el-descriptions-item>
        </el-descriptions>
        <el-alert
          v-if="batchResult.message"
          type="warning"
          :closable="false"
          show-icon
          :title="batchResult.message"
          class="mb-16"
        />
        <el-table
          v-if="batchResult.items?.length"
          :data="batchResult.items"
          size="small"
          max-height="360"
        >
          <el-table-column prop="name" label="节点" min-width="160" show-overflow-tooltip />
          <el-table-column label="结果" width="80">
            <template #default="{ row }">
              <el-tag :type="batchStatusType(row.status)" size="small">
                {{ batchStatusLabel(row.status) }}
              </el-tag>
            </template>
          </el-table-column>
          <el-table-column label="说明" min-width="180" show-overflow-tooltip>
            <template #default="{ row }">{{ row.error || '-' }}</template>
          </el-table-column>
        </el-table>
      </template>
      <template #footer>
        <el-button @click="batchResultVisible = false">
          {{ batchAuditing ? '后台执行' : '关闭' }}
        </el-button>
      </template>
    </el-dialog>
  </div>
</template>

<style scoped lang="scss">
.card-title {
  font-size: 16px;
  font-weight: 600;
}

.batch-waiting {
  min-height: 120px;
}

.detail-desc {
  padding: 8px 12px;
  background: #f5f7fa;
  border-radius: 4px;
  color: #606266;
  line-height: 1.6;
  white-space: pre-wrap;
  word-break: break-all;
}

.ml-8 {
  margin-left: 8px;
}

.ai-result-conclusion {
  display: flex;
  align-items: center;
  margin-bottom: 12px;
}

.ai-result-reason {
  padding: 12px;
  background: #f5f7fa;
  border-radius: 4px;
  color: #606266;
  line-height: 1.7;
  white-space: pre-wrap;
  word-break: break-all;
}
</style>
