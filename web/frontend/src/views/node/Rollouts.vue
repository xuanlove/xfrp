<script setup lang="ts">
import { computed, onUnmounted, reactive, ref, watch } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { useRoute, useRouter } from 'vue-router'
import * as api from '@/api/rollout'

const router = useRouter()
const route = useRoute()
const page = ref(1)
const list = ref<api.Catalog>({ nodes: [], groups: [], plans: [], total: 0 })
const plan = ref<api.Plan>()
const busy = ref(false)
const failure = ref('')
const groupName = ref('')
const note = ref('')
const selected = ref<number[]>([])
const form = reactive<{ title: string; allowPorts: string; node_ids: number[]; batch_size: number; group_id?: number }>({
  title: '', allowPorts: '', node_ids: [], batch_size: 2,
})
const labels: Record<string, string> = {
  previewing: '预检中', blocked: '预检未通过', ready: '等待试点', running: '下发中', waiting: '等待下一批确认',
  manual: '等待人工验收', verifying: '核对生效情况', paused: '已暂停', completed: '全部通过',
  rolling_back: '回滚中', rollback_done: '本次回滚已结束', checking: '等待预检', pending: '未执行',
  failed: '下发前已停止', probe_failed: '验收失败', uncertain: '结果未知', skipped: '已跳过',
  applied: '已生效', rolled_back: '已恢复',
}
const active = computed(() => !!plan.value && ['previewing', 'running', 'rolling_back', 'verifying'].includes(plan.value.state))
const current = computed(() => plan.value?.items.find(i => i.id === plan.value?.current))
const canBack = computed(() => plan.value && current.value?.status !== 'uncertain'
  && ['completed','waiting','paused','rollback_done'].includes(plan.value.state))
const canSelect = (i: api.Target) => canBack.value && i.direction === 'apply' && ['applied','probe_failed'].includes(i.status)
const nodeName = (id: number) => list.value.nodes.find(i => i.id === id)?.name || '节点 #' + id
const batch = (n: number) => n === 0 ? 1 : Math.floor((n-1) / form.batch_size) + 2
const version = (v?: number) => v ? 'v' + v : '—'
const ports = (ranges?: api.PortRange[]) => ranges ? ranges.map(r => r.single || r.start + '–' + r.end).join(', ') || '不限' : '未读取'
function chooseGroup(id?: number) {
  form.node_ids = [...(list.value.groups.find(g => g.id === id)?.node_ids || [])]
}

let generation = 0
let timer: ReturnType<typeof setTimeout>
async function refresh() {
  const token = ++generation
  clearTimeout(timer)
  try {
    const id = Number(route.query.plan)
    const data = await api.catalog(page.value)
    const value = id ? await api.detail(id) : undefined
    if (token !== generation) return
    list.value = data
    if (value?.revision !== plan.value?.revision || value?.id !== plan.value?.id) {
      selected.value = []
      note.value = ''
    }
    plan.value = value
    failure.value = ''
    if (active.value && value?.job_status !== 'failed') timer = setTimeout(refresh, 2500)
  } catch (e: any) {
    if (token === generation) failure.value = e.message
  }
}
watch(() => route.query.plan, () => { plan.value = undefined; refresh() }, { immediate: true })
onUnmounted(() => { ++generation; clearTimeout(timer) })

async function run(fn: () => Promise<void>) {
  if (busy.value) return
  busy.value = true
  try {
    await fn()
    await refresh()
  } catch (e: any) {
    if (e !== 'cancel' && e !== 'close') {
      ElMessage.error(e.message || '操作未完成')
      await refresh()
    }
  } finally {
    busy.value = false
  }
}

function saveGroup() {
  run(async () => {
    const group = await api.createGroup(groupName.value, form.node_ids)
    form.group_id = group.id
    groupName.value = ''
    ElMessage.success('已保存分组')
  })
}
function deleteGroup() {
  const id = form.group_id
  if (!id) return
  run(async () => {
    await ElMessageBox.confirm('删除分组后，已创建的变更仍保留原清单。', '删除分组', { confirmButtonText: '确认删除', cancelButtonText: '取消' })
    await api.removeGroup(id)
    form.group_id = undefined
  })
}
function create() {
  run(async () => {
    const data = await api.preview(form)
    page.value = 1
    await router.push({ query: { plan: data.id } })
  })
}
function command(action: string, title: string) {
  const p = plan.value
  if (!p) return
  const ids = [...selected.value]
  const params = action === 'rollback' ? { node_ids: ids }
    : ['accept','reject'].includes(action) ? { node_id: p.current, note: note.value } : {}
  const targets = p.items.filter(i => action === 'start' ? i.batch === p.batch + 1
    : action === 'rollback' ? ids.includes(i.id) : i.id === p.current)
  const text = targets.map(i => i.name + (action === 'rollback' ? ' 恢复至 ' + version(i.base) + ' 的端口范围' : '')).join('、')
  run(async () => {
    await ElMessageBox.confirm('变更 #' + p.id + ' · ' + p.title + '。' + text + '。' +
      (action === 'start' ? '允许端口将改为 ' + ports(targets[0]?.after) + '。遇到异常将暂停。'
        : action === 'rollback' ? '若有后续修改，将跳过对应节点。' : '请核对当前节点状态和验收记录。'),
    title, { type: 'warning', confirmButtonText: '确认操作', cancelButtonText: '取消' })
    await api.act(p.id, p.revision, action, params)
  })
}
</script>

<template>
  <div class="rollouts">
    <div class="flex-between">
      <div><h2>分批变更</h2><small>自营 XFrp 节点 · 仅调整允许端口 · 首台试点后逐批确认</small></div>
      <div><el-button :disabled="busy" @click="refresh">刷新进度</el-button>
        <el-button v-if="route.query.plan" :disabled="busy" @click="router.push('/rollouts')">新建变更</el-button></div>
    </div>
    <el-alert v-if="failure" :closable="false" type="error" :title="failure" />
    <el-card v-if="!route.query.plan" shadow="never">
      <template #header><strong>新建端口变更</strong></template>
      <el-form label-position="top" :disabled="busy">
        <div class="fields">
          <el-form-item label="变更名称"><el-input v-model="form.title" maxlength="100" placeholder="例如 华东节点端口调整" /></el-form-item>
          <el-form-item label="使用已保存的分组"><div class="row">
            <el-select v-model="form.group_id" placeholder="按分组选择，或直接勾选节点" clearable @change="chooseGroup">
              <el-option v-for="g in list.groups" :key="g.id" :value="g.id" :label="g.name" />
            </el-select>
            <el-button v-if="form.group_id" type="danger" link @click="deleteGroup">删除分组</el-button>
          </div></el-form-item>
        </div>
        <el-form-item label="自营节点 · 按选择顺序执行，第一台为试点">
          <el-checkbox-group v-model="form.node_ids" :max="50" class="choices" @change="form.group_id = undefined">
            <el-checkbox v-for="node in list.nodes" :key="node.id" :value="node.id">{{ node.name }} #{{ node.id }}</el-checkbox>
          </el-checkbox-group>
          <el-empty v-if="!list.nodes.length" description="暂无自营节点" :image-size="44" />
        </el-form-item>
        <div class="row group">
          <el-input v-model="groupName" maxlength="80" placeholder="分组名称" />
          <el-button :disabled="!groupName.trim() || !form.node_ids.length" @click="saveGroup">保存所选分组</el-button>
        </div>
        <div class="fields">
          <el-form-item label="允许端口范围"><el-input v-model="form.allowPorts" maxlength="512" placeholder="例如 10000-20000,30000" /></el-form-item>
          <el-form-item label="试点后每批台数"><el-input-number v-model="form.batch_size" :min="1" :max="10" :precision="0" /></el-form-item>
        </div>
        <div v-if="form.node_ids.length" class="sequence">
          <el-tag v-for="(id,n) in form.node_ids" :key="id" :type="n ? 'info' : 'primary'">{{ n ? '第 ' + batch(n) + ' 批' : '试点' }} · {{ nodeName(id) }}</el-tag>
        </div>
        <p>预检会固定节点清单、读取版本和在线代理，不会写入节点。请确保默认队列 Worker 正在运行。</p>
        <el-button type="primary" :disabled="!form.node_ids.length || !form.title.trim() || !form.allowPorts.trim() || !form.batch_size" @click="create">创建并预检</el-button>
      </el-form>
    </el-card>
    <el-card v-if="plan" shadow="never">
      <template #header><div class="flex-between">
        <strong>#{{ plan.id }}　{{ plan.title }}</strong>
        <el-tag :type="['paused','blocked'].includes(plan.state) ? 'danger' : active ? 'primary' : 'info'">{{ labels[plan.state] }}</el-tag>
      </div></template>
      <p>{{ plan.author }} · {{ plan.created_at }} · 共 {{ plan.items.length }} 台 · 已通过 {{ plan.items.filter(i => i.status === 'applied').length }} 台</p>
      <el-alert v-if="plan.job_status === 'failed'" type="error" :closable="false" title="队列步骤失败。检查权限和 Worker，再恢复任务。已登记版本只做复核。" />
      <el-alert v-else-if="active" type="info" :closable="false" :title="'默认队列任务 #' + plan.job_id + ' · ' + current?.name + '。页面会自动刷新，长时间未更新请检查 Worker。'" />
      <el-alert v-if="plan.state === 'blocked'" type="error" :closable="false" title="预检未通过，未下发任何节点。处理下表中的问题后重新创建变更。" />
      <el-alert v-if="plan.state === 'paused'" type="warning" :closable="false" title="已停止后续调度。请核对失败节点和未执行清单，结果未知时请先复核。系统不会重复下发，复核前不能发起回滚。" />
      <div class="scroll"><table>
        <thead><tr><th>批次 / 节点</th><th>基准 → 目标 / 回滚版本</th><th>允许端口变更</th><th>代理及验收</th><th>状态 / 记录</th><th v-if="canBack">回滚</th></tr></thead>
        <tbody><tr v-for="item in plan.items" :key="item.id">
          <td>{{ item.batch === 1 ? '试点' : '第 ' + item.batch + ' 批' }}<br><b>{{ item.name }}</b> #{{ item.id }}</td>
          <td>{{ version(item.base) }} → {{ version(item.target) }}<br><small v-if="item.rollback_version">回滚 {{ version(item.rollback_version) }}</small></td>
          <td>{{ ports(item.before) }} → {{ ports(item.after) }}<br><small v-if="item.before">预计无需重启</small></td>
          <td>在线 {{ item.online ?? '—' }} · {{ item.probe === 'echo' ? '受控收发' : item.probe ? '人工验收' : '待确认' }}
            <div v-for="pr in item.affected" :key="pr.name" class="risk">受影响 {{ pr.name }} / {{ pr.type }} {{ pr.port }}</div></td>
          <td><b>{{ labels[item.status] }}</b><br>{{ item.message }}
            <details v-if="item.events.length"><summary>查看记录</summary>
              <p v-for="(ev,i) in item.events" :key="i">{{ ev.at }} · {{ ev.operator }} · {{ ev.direction === 'rollback' ? '回滚' : '变更' }} {{ version(ev.version) }}<br>{{ ev.message }}</p>
            </details></td>
          <td v-if="canBack"><el-checkbox-group v-if="canSelect(item)" v-model="selected"><el-checkbox :value="item.id">恢复 {{ version(item.base) }}</el-checkbox></el-checkbox-group></td>
        </tr></tbody>
      </table></div>
      <div v-if="plan.state === 'manual'" class="manual">
        <strong>{{ current?.name }} · 请通过实际隧道收发数据，再记录验收结果</strong>
        <el-input v-model="note" type="textarea" maxlength="240" placeholder="记录验证方法和结果，请勿填写凭据" />
      </div>
      <div class="actions" v-if="!failure">
        <el-button v-if="plan.job_status === 'failed'" :disabled="busy" @click="command('recover', '恢复任务')">恢复任务</el-button>
        <el-button v-if="plan.state === 'ready'" :disabled="busy" type="primary" @click="command('start', '确认试点')">试点第一台</el-button>
        <el-button v-if="plan.state === 'waiting'" :disabled="busy" type="primary" @click="command('start', '继续下一批')">执行第 {{ plan.batch + 1 }} 批</el-button>
        <template v-if="plan.state === 'manual'">
          <el-button type="primary" :disabled="busy || !note.trim()" @click="command('accept', '人工验收通过')">验收通过</el-button>
          <el-button type="danger" :disabled="busy || !note.trim()" @click="command('reject', '验收失败')">验收失败并暂停</el-button>
        </template>
        <el-button v-if="plan.state === 'paused' && ['uncertain','probe_failed'].includes(current?.status || '')" :disabled="busy" @click="command('recheck', '只复核当前版本和收发')">复核结果</el-button>
        <el-button v-if="plan.state === 'paused' && plan.resumable" :disabled="busy" @click="command('resume', '恢复当前批次')">恢复当前批次</el-button>
        <el-button v-if="canBack" type="danger" plain :disabled="busy || !selected.length" @click="command('rollback', '逐台回滚')">回滚选中节点</el-button>
      </div>
    </el-card>
    <el-card shadow="never">
      <template #header><strong>变更历史</strong></template>
      <div v-for="r in list.plans" :key="r.id" class="history">
        <el-button type="primary" link :disabled="busy" @click="router.push({ query: { plan: r.id } })">#{{ r.id }}　{{ r.title }}</el-button>
        <small>{{ r.author }} · {{ r.created_at }} · {{ labels[r.state] }}</small>
      </div>
      <el-empty v-if="!list.plans.length" :image-size="48" description="暂无变更" />
      <el-pagination v-if="list.total > 20" v-model:current-page="page" layout="prev, pager, next" :page-size="20" :total="list.total" @current-change="refresh" />
    </el-card>
  </div>
</template>

<style scoped>
.rollouts { display: grid; gap: 18px; grid-template-columns: minmax(0, 1fr); }
h2 { margin: 0 0 5px; }
small, p { color: var(--el-text-color-secondary); font-size: 13px; line-height: 1.6; }
.fields { display: grid; gap: 0 24px; grid-template-columns: repeat(2,minmax(0,1fr)); }
.row, .history, .actions, .sequence { display: flex; align-items: center; gap: 10px; width: 100%; }
.row .el-select { min-width: 0; }
.history { justify-content: space-between; padding: 10px 0; border-bottom: 1px solid var(--el-border-color-lighter); flex-wrap: wrap; }
.group { margin-bottom: 18px; max-width: 480px; }
.choices { max-height: 225px; overflow: auto; width: 100%; }
.actions, .sequence { flex-wrap: wrap; }
.actions .el-button { margin-left: 0; }
.scroll { overflow-x: auto; margin: 16px 0; }
table { width: 100%; min-width: 830px; border-collapse: collapse; line-height: 1.7; font-size: 14px; }
td, th { border-bottom: 1px solid var(--el-border-color-lighter); padding: 12px; text-align: left; vertical-align: top; overflow-wrap: anywhere; max-width: 270px; }
th { background: var(--el-fill-color-light); }
summary { cursor: pointer; color: var(--el-color-primary); }
.risk { color: var(--el-color-danger); }
.manual { margin: 16px 0; display: grid; gap: 12px; }
@media(max-width: 800px) {
  .fields { grid-template-columns: minmax(0,1fr); }
  .flex-between { flex-wrap: wrap; gap: 12px; }
}
</style>
