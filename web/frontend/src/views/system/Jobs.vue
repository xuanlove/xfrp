<script setup lang="ts">
import { computed, onUnmounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { getJob, listJobs, recheckJob } from '@/api/job'
import { useAuthStore } from '@/stores/auth'
import { taskSummary as summary, outcomes } from '@/utils/taskSummary'
import type { Job } from '@/types'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const labels: Record<string, string> = {
  rollout_step: '分批变更步骤', notification_delivery: '通知投递',
  node_health_check_batch: '自营节点巡检', node_recheck: '自营单节点复查',
  public_node_health_check_batch: '公共节点巡检', public_node_recheck: '公共单节点复查',
  public_node_auto_audit_batch: '批量 AI 审核', public_node_auto_audit: '单节点 AI 审核',
  dashboard_token_refresh_batch: '令牌刷新', notify_audit_result: '审核通知',
}
const states: Record<string, string> = { pending: '待执行', processing: '执行中', completed: '已完成', failed: '失败' }
const available = computed(() => Object.keys(labels).filter(key => (auth.canManageAllPublicNodes && query.scope !== 'node') || key.startsWith('node_')))
const rows = ref<Job[]>([])
const count = ref(0)
const current = ref<Job>()
const busy = ref(false)
const retrying = ref(0)
const failure = ref('')
const query = reactive({ keyword: '', type: '', status: String(route.query.status || ''), page: 1, pageSize: 20,
  node_id: String(route.query.node_id || ''), scope: String(route.query.scope || '') })
const dates = ref<string[]>([])
const drawer = computed(() => !!route.query.id)
let version = 0
let timer: ReturnType<typeof setTimeout> | undefined

async function load(reset = false, silent = false) {
  const token = ++version
  clearTimeout(timer)
  if (reset) query.page = 1
  if (!silent) busy.value = true
  failure.value = ''
  const id = Number(route.query.id)
  if (current.value?.id !== id) current.value = undefined
  try {
    const [list, job] = await Promise.all([
      listJobs({ ...query, from: dates.value?.[0], to: dates.value?.[1] }),
      id ? getJob(id) : Promise.resolve(undefined),
    ])
    if (token !== version) return
    rows.value = list.items
    count.value = list.total
    current.value = job
    if ((job ? [job] : list.items).some(x => ['pending', 'processing'].includes(x.status))) {
      timer = setTimeout(() => load(false, true), 5000)
    }
  } catch (e) {
    if (token === version) failure.value = e instanceof Error ? e.message : '读取任务失败'
  } finally {
    if (token === version) busy.value = false
  }
}
function reset() {
  dates.value = []
  Object.assign(query, { type: '', keyword: '', status: '', node_id: '', scope: '' })
  void router.replace('/jobs')
  void load(true)
}
function open(id?: number) {
  void router.replace({ path: '/jobs', query: { ...route.query, id: id ? String(id) : undefined } })
}
async function recheck(id: number) {
  if (!current.value || retrying.value) return
  const parent = current.value.id
  retrying.value = id
  try {
    const res = await recheckJob(parent, id)
    ElMessage.success(res.existing ? '已打开原复查任务' : '已提交单节点复查')
    if (Number(route.query.id) === parent) open(res.job_id)
  } finally { retrying.value = 0 }
}
watch(() => route.query.id, () => load(), { immediate: true })
onUnmounted(() => { version++; clearTimeout(timer) })
</script>

<template>
  <div class="app-container">
    <div class="flex-between mb-16">
      <h2>任务中心</h2>
      <el-button @click="load()" :loading="busy">刷新</el-button>
    </div>
    <el-card shadow="never" class="mb-16">
      <el-form inline @submit.prevent="load(true)">
        <el-form-item label="类型"><el-select v-model="query.type" clearable placeholder="全部类型" style="width:170px">
          <el-option v-for="key in available" :key="key" :value="key" :label="labels[key]" />
        </el-select></el-form-item>
        <el-form-item label="状态"><el-select v-model="query.status" clearable placeholder="全部状态" style="width:120px">
          <el-option v-for="(name,key) in states" :key="key" :value="key" :label="name" />
        </el-select></el-form-item>
        <el-form-item><el-input v-model="query.keyword" clearable placeholder="任务编号" style="width:124px" /></el-form-item>
        <el-form-item><el-input v-model="query.node_id" clearable placeholder="节点 ID" style="width:120px" /></el-form-item>
        <el-form-item><el-date-picker v-model="dates" type="daterange" value-format="YYYY-MM-DD" start-placeholder="开始日期" end-placeholder="结束日期" style="width: min(270px, 70vw)" /></el-form-item>
        <el-form-item><el-button type="primary" native-type="submit">查询</el-button><el-button @click="reset">重置</el-button></el-form-item>
      </el-form>
      <el-tag v-if="query.scope === 'node'" closable @close="query.scope = ''; load(true)">仅自营巡检</el-tag>
    </el-card>
    <el-alert v-if="failure" type="error" :title="failure" :closable="false" />
    <el-card shadow="never" v-loading="busy">
      <el-table :data="rows" stripe empty-text="没有匹配的任务">
        <el-table-column label="任务" width="94"><template #default="{ row }">
          <el-button link type="primary" @click="open(row.id)">#{{ row.id }}</el-button>
        </template></el-table-column>
        <el-table-column label="类型 / 目标" min-width="165"><template #default="{ row }">
          {{ labels[row.type] || row.type }} {{ row.node_id ? '#' + row.node_id : '' }}
        </template></el-table-column>
        <el-table-column prop="operator" label="发起人" min-width="95" />
        <el-table-column label="执行状态" width="108"><template #default="{ row }">
          <el-tag :type="row.status === 'failed' ? 'danger' : row.status === 'completed' ? 'success' : 'info'">{{ states[row.status] }}</el-tag>
        </template></el-table-column>
        <el-table-column label="业务结果" min-width="220"><template #default="{ row }">{{ summary(row) }}</template></el-table-column>
        <el-table-column label="尝试" width="78"><template #default="{ row }">{{ row.attempts }}/{{ row.max_attempts }}</template></el-table-column>
        <el-table-column prop="create_time" label="提交时间" width="175" />
        <el-table-column label="下次可执行" width="175"><template #default="{ row }">{{ row.status === 'pending' ? row.available_at : '—' }}</template></el-table-column>
        <el-table-column label="操作" fixed="right" width="76"><template #default="{ row }">
          <el-button type="primary" link @click="open(row.id)">详情</el-button>
        </template></el-table-column>
      </el-table>
      <el-pagination v-model:current-page="query.page" :total="count" :page-size="query.pageSize" layout="total, prev, pager, next"
        :pager-count="5" @current-change="load()" />
    </el-card>
    <el-drawer :model-value="drawer" @close="open()" :title="'任务 #' + route.query.id" size="min(740px, 96vw)">
      <el-alert v-if="failure" type="error" :title="failure" :closable="false" />
      <template v-if="current">
        <el-descriptions :column="1" border>
          <el-descriptions-item label="任务">{{ labels[current.type] }} · {{ states[current.status] }} · {{ current.operator }}</el-descriptions-item>
          <el-descriptions-item label="执行结果">{{ summary(current) }}</el-descriptions-item>
          <el-descriptions-item label="提交 / 结束">{{ current.create_time }} / {{ current.finished_at || '—' }}</el-descriptions-item>
          <el-descriptions-item v-if="current.error" label="最近异常">{{ current.error }}</el-descriptions-item>
        </el-descriptions>
        <div class="links">
          <el-button v-if="current.parent_id" link type="primary" @click="open(current.parent_id)">原任务 #{{ current.parent_id }}</el-button>
          <el-button v-if="current.parent_id && auth.canViewAuditLogs" link type="primary"
            @click="router.push('/audit-logs?target_type=job&target_id=' + current.id)">查看复查审计</el-button>
          <el-button link @click="load()">刷新结果</el-button>
        </div>
        <el-table v-if="current.result?.items?.length" :data="current.result.items" stripe>
          <el-table-column label="节点" min-width="116"><template #default="{ row }">#{{ row.id }} {{ row.name }}</template></el-table-column>
          <el-table-column label="本次结果" min-width="92"><template #default="{ row }">
            {{ row.refreshed_at ? '已刷新' : outcomes[row.raw_status || row.status] || '—' }}
          </template></el-table-column>
          <el-table-column label="诊断" min-width="162"><template #default="{ row }">{{ row.error || '—' }}</template></el-table-column>
          <el-table-column width="90"><template #default="{ row }">
            <el-button v-if="row.recheck" type="primary" link :loading="retrying === row.id" :disabled="!!retrying" @click="recheck(row.id)">复查</el-button>
          </template></el-table-column>
        </el-table>
      </template>
      <el-skeleton v-else-if="busy" animated />
    </el-drawer>
  </div>
</template>

<style scoped>
h2 { margin: 0; }
.el-pagination { margin-top: 14px; overflow: auto; }
.el-form-item { margin: 5px 12px 5px 0; }
.links { display: flex; gap: 12px; margin: 14px 0; flex-wrap: wrap; }
</style>
