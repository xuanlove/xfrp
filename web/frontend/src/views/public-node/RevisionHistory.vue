<script setup lang="ts">
import { computed, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { http } from '@/api/http'
import type { DirectoryRevision, PublicNode } from '@/types'

const props = defineProps<{ node: PublicNode; compact?: boolean; owner?: boolean; manage?: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const labels: Record<string,string> = { name:'节点名称', server_addr:'服务器地址', server_port:'服务器端口',
  country:'国家', region:'地区', bandwidth_limit:'带宽', is_free:'计费', description:'节点说明' }
const statuses = { approved:'已通过', rejected:'已驳回', pending:'待审核', withdrawn:'已撤回' }
const revisions = computed(() => props.node.revisions?.slice(0, props.compact ? 1 : undefined) ?? [])
const pending = computed(() => props.node.review_pending || props.node.audit_status === 'pending')
const dialog = ref(false)
const draft = ref<Record<string, any>>({})
const busy = ref(false)

function changes(r:DirectoryRevision) {
  return Object.keys(r.after).filter(k => r.before[k] !== r.after[k])
}
function value(k:string, v?:number|string) {
  if (v === undefined || v === '') return '—'
  return k === 'is_free' ? (Number(v) ? '免费' : '收费') : v
}
function edit() {
  const last = revisions.value[0]
  const data = last?.status === 'rejected' ? last.after : props.node as unknown as Record<string,unknown>
  draft.value = Object.fromEntries(Object.keys(labels).map(k => [k, data[k] ?? '']))
  draft.value.is_free = Number(draft.value.is_free)
  dialog.value = true
}
async function submit(withdraw = false) {
  if (busy.value) return
  busy.value = true
  try {
    if (withdraw) await ElMessageBox.confirm('立即从目录移除并取消待审版本。恢复公开需要重新确认。', '确认撤回', { confirmButtonText:'确认撤回',cancelButtonText:'取消' })
    await http.post('/admin/public-nodes/' + props.node.id + (withdraw ? '/withdraw' : '/revisions'),
      withdraw ? {} : { ...draft.value, revision:props.node.review_seq })
    ElMessage.success(withdraw ? '已停止公开' : '修订已提交，等待审核')
    dialog.value = false
    emit('changed')
  } catch (e:any) {
    if (e instanceof Error) ElMessage.error(e.message)
  } finally { busy.value = false }
}
</script>

<template>
  <div class="history" :class="{ compact }">
    <div v-if="manage" class="actions">
      <strong>提交与复审</strong>
      <el-button v-if="owner && !pending" type="primary" size="small" @click="edit">提交修订</el-button>
      <el-button v-if="node.is_visible || pending" type="danger" plain size="small" :disabled="busy" @click="submit(true)">撤回公开与待审版本</el-button>
    </div>
    <p v-if="pending && node.audit_status === 'approved' && node.is_visible" class="hint">待审期间仍展示原审核版</p>
    <p v-if="!revisions.length">历史版本未记录，请核对当前资料</p>
    <article v-for="r in revisions" :key="r.revision">
      <div class="actions">
        <strong>第 {{ r.revision }} 版 · {{ statuses[r.status] }}</strong>
        <small>{{ r.submitted_at }}</small>
      </div>
      <div v-for="key in changes(r)" :key="key" class="difference">
        <span>{{ labels[key] }}</span>
        <div><del v-if="key in r.before">{{ value(key,r.before[key]) }}</del>
          <span v-if="key in r.before"> → </span><b>{{ value(key,r.after[key]) }}</b></div>
      </div>
      <p v-if="r.before.server_addr && (r.before.server_addr !== r.after.server_addr || r.before.server_port !== r.after.server_port)" class="hint">更换地址或端口会重置巡检数据和公开字段授权。</p>
      <p v-if="r.ai">AI 建议 · {{ r.ai.approve === null ? '待定' : r.ai.approve ? '通过' : '驳回' }} · {{ r.ai.reason }}</p>
      <p v-if="r.decided_at">{{ r.reviewer }} {{ r.decided_at }}　{{ r.remark }}</p>
    </article>
    <el-dialog v-if="manage" v-model="dialog" title="修订目录资料" width="min(540px,94vw)" append-to-body>
      <el-alert title="审核通过后更新目录。更换地址或端口会清空原巡检记录，并需重新授权公开字段。" :closable="false" />
      <el-form label-position="top" style="margin-top:14px" :disabled="busy">
        <el-form-item v-for="(label,key) in labels" :key="key" :label="label">
          <el-input-number v-if="key==='server_port'" :min="1" :max="65535" v-model="draft[key]" :precision="0" />
          <el-switch v-else-if="key==='is_free'" v-model="draft[key]" :active-value="1" :inactive-value="0" active-text="免费" />
          <el-input v-else v-model="draft[key]" :type="key==='description' ? 'textarea' : 'text'" :placeholder="label" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialog=false">取消</el-button>
        <el-button type="primary" :loading="busy" @click="submit()">提交复审</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<style scoped>
.history{margin:12px 0 24px;line-height:1.6;font-size:14px;overflow-wrap:anywhere}
.actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
article{padding:12px 15px;margin:9px 0;background:var(--el-fill-color-lighter);border-radius:8px}
.difference{display:grid;grid-template-columns:78px 1fr;gap:4px;margin-top:5px}
.difference>span,del,small{color:var(--el-text-color-secondary)}
b{font-weight:500;color:var(--el-color-primary-dark-2)}
.compact,.compact article{background:none;margin:0;padding:0;font-size:13px}
.hint{color:var(--el-color-warning-dark-2)}p{margin:6px 0 0}
</style>
