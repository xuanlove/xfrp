<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { operations, type OperationsReport } from '@/api/job'

const router = useRouter()
const report = ref<OperationsReport>()
const busy = ref(false)
const failure = ref('')
const labels: Record<string, string> = {
  disabled: '已关闭', ok: '正常', stale: '已过期', running: '执行中', failed: '执行失败', unknown: '暂无记录',
}
const commands: Record<string, string> = {
  'node-monitor': '自营巡检', 'public-node-monitor': '公共巡检', 'token-refresh': '令牌刷新',
  'ai-audit': '自动审核', cleanup: '数据清理', backup: '数据库备份',
}
function stamp(time?: number | null) {
  return time ? new Date(time * 1000).toLocaleString('zh-CN', { hour12: false }) : '—'
}
const cards = computed(() => {
  const r = report.value
  if (!r) return []
  return [
    { name: 'PHP ' + r.php, issue: r.missing.length ? '缺少 ' + r.missing.join('、') : '', note: '当前 Web 环境所需扩展' },
    { name: r.database.toUpperCase(), issue: r.migration ? '' : '请备份后执行 php think xfrp:install --upgrade', note: '数据库连接与本期表结构' },
    { name: 'Web 运行目录', issue: r.runtime, note: '临时文件创建、写入、读回和删除' },
    { name: 'CLI 运行目录', issue: r.cli?.runtime, note: r.cli ? 'PHP ' + r.cli.php + ' · ' + stamp(r.cli.at) : '执行 php think xfrp:doctor 后刷新' },
  ]
})
async function refresh() {
  if (busy.value) return
  busy.value = true
  failure.value = ''
  try { report.value = await operations() }
  catch { failure.value = '无法读取最新状态，请检查后台连接和数据库。已有记录仅供参考。' }
  finally { busy.value = false }
}
onMounted(refresh)
</script>

<template>
  <div class="app-container operations">
    <div class="flex-between">
      <div><h2>运行状态</h2><small>上次检查 {{ stamp(report?.now) }}</small></div>
      <el-button type="primary" :loading="busy" @click="refresh">重新检测</el-button>
    </div>
    <el-alert v-if="failure" type="warning" :title="failure" :closable="false" />
    <template v-if="report">
      <div class="checks">
        <el-card v-for="card in cards" :key="card.name" shadow="never">
          <div class="flex-between"><strong>{{ card.name }}</strong>
            <el-tag :type="card.issue === undefined ? 'info' : card.issue ? 'danger' : 'success'">
              {{ card.issue === undefined ? '未检查' : card.issue ? '异常' : '通过' }}
            </el-tag>
          </div>
          <p>{{ card.issue || card.note }}</p>
        </el-card>
      </div>
      <el-card shadow="never">
        <template #header><div class="flex-between"><strong>默认队列 · 常驻 Worker</strong>
          <el-button link type="primary" @click="router.push('/jobs')">任务中心 →</el-button>
        </div></template>
        <div class="metrics">
          <span>心跳 <el-tag :type="report.worker.state === 'ok' ? 'success' : 'warning'">{{ labels[report.worker.state] }}</el-tag></span>
          <span>到期待执行 <b>{{ report.worker.due }}</b></span>
          <span>最长等待 <b>{{ report.worker.wait }} 秒</b></span>
          <span>处理中 <b>{{ report.worker.stats.processing }}</b></span>
          <span>超期租约 <b>{{ report.worker.stats.lease_expired }}</b></span>
        </div>
        <p>最近心跳 {{ stamp(report.worker.at) }} · 超过 {{ report.worker.limit }} 秒未更新将提示过期。</p>
        <el-alert v-if="report.worker.state !== 'ok'" type="warning" :closable="false"
          title="检查 php think xfrp:queue-work 守护进程或耗时任务。仅执行 --once 不会产生常驻心跳。" />
        <el-alert v-if="report.worker.wait > 600 || report.worker.stats.lease_expired" type="warning"
          title="存在等待超 10 分钟的任务或超期租约，请核查消费能力与失败日志。" :closable="false" />
      </el-card>
      <el-card shadow="never">
        <template #header><strong>定时命令</strong></template>
        <el-table :data="report.schedules" stripe>
          <el-table-column label="命令" min-width="205"><template #default="{ row }">{{ commands[row.name] }}<br><small>xfrp:{{ row.name }}</small></template></el-table-column>
          <el-table-column label="状态" width="110"><template #default="{ row }">
            <el-tag :type="row.state === 'ok' ? 'success' : ['failed', 'stale'].includes(row.state) ? 'danger' : 'info'">{{ labels[row.state] }}</el-tag>
          </template></el-table-column>
          <el-table-column label="预期间隔" width="108"><template #default="{ row }">{{ row.interval / 60 }} 分钟</template></el-table-column>
          <el-table-column label="最近启动" min-width="162"><template #default="{ row }">{{ stamp(row.start) }}</template></el-table-column>
          <el-table-column label="结束 / 退出码" min-width="198"><template #default="{ row }">{{ stamp(row.end) }} / {{ row.exit ?? '—' }}</template></el-table-column>
          <el-table-column label="最近成功" min-width="162"><template #default="{ row }">{{ stamp(row.success) }}</template></el-table-column>
        </el-table>
        <p>超过两个预期间隔未启动，请核对 crontab 或计划任务。异步命令成功仅表示入队成功，实际结果请看任务中心。手动执行相同命令也会留下记录。</p>
      </el-card>
    </template>
  </div>
</template>

<style scoped>
.operations { display: grid; gap: 16px; grid-template-columns: minmax(0, 1fr); }
h2 { margin: 0 0 5px; }
.checks { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 218px), 1fr)); gap: 12px; }
p, small { color: var(--el-text-color-secondary); line-height: 1.65; overflow-wrap: anywhere; }
p { margin: 10px 0 0; font-size: 13px; }
.metrics { display: flex; gap: 18px 32px; flex-wrap: wrap; align-items: center; }
.metrics b { margin-left: 6px; font-size: 18px; }
.el-alert { margin-top: 10px; }
</style>
