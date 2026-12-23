<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { http } from '@/api/http'
import { useAuthStore } from '@/stores/auth'

interface Attempt {
  id:number; event_id:string; event_type:string; channel:string; node_id:number; attempt_no:number
  created_at:string; finished_at?:string; state:string; detail:string; operator_name:string
  job_id?:number; job_status?:string; can_resend:boolean
}
const auth = useAuthStore()
const page = ref(1), total = ref(0), filter = ref(''), signed = ref(false), busy = ref(false)
const rows = ref<Attempt[]>([])
const events:Record<string,string> = { node_audit_result:'社区审核', node_status_change:'自营节点状态',
  public_node_status_change:'公共节点状态', notification_test:'测试投递' }
const states:Record<string,string> = { accepted:'对端已接受', uncertain:'投递不确定', rejected:'未接受',
  skipped:'未启用', queued:'等待处理' }
const jobs:Record<string,string> = { pending:'排队中', processing:'执行中', completed:'任务完成', failed:'任务失败' }
let timer:ReturnType<typeof setTimeout>
let generation = 0
async function load(reset=false) {
  const ticket = ++generation
  clearTimeout(timer)
  if (reset) page.value=1
  try {
    const data = await http.get<{items:Attempt[];total:number;signed:boolean}>('/admin/notifications',
      { page:page.value, event_id:filter.value.trim() })
    if (ticket !== generation) return
    rows.value=data.items
    total.value=data.total
    signed.value=data.signed
    if (data.items.some(r=>r.job_status==='pending'||r.job_status==='processing')) timer=setTimeout(()=>load(),3000)
  } catch(e:any) { ElMessage.error(e.message) }
}
async function send(channel:string,row?:Attempt) {
  if(busy.value)return
  busy.value=true
  try {
    const target = channel==='email'?'当前超级管理员邮箱':'已保存的 Webhook 地址'
    await ElMessageBox.confirm(row ? '请先核对接收端。原投递可能已经送达，补发会再次发送同一事件。'
      : '使用已保存的设置，向'+target+'发送一条测试通知。',row?'确认补发':'确认测试投递',
      {confirmButtonText:row?'确认补发':'确认投递',cancelButtonText:'取消',type:'warning'})
    const data=await http.post<{event_id:string}>('/admin/notifications/'+(row?row.id+'/resend':'test'),{channel,confirm:true})
    ElMessage.success('任务已入队，请核对渠道回执')
    filter.value=data.event_id
    await load(true)
  } catch(e:any){if(e instanceof Error) ElMessage.error(e.message)}
  finally{busy.value=false}
}
onMounted(()=>load())
onUnmounted(()=>{++generation;clearTimeout(timer)})
</script>

<template>
  <div class="app-container">
    <el-card shadow="never">
      <template #header><div class="toolbar">
        <strong>通知投递</strong>
        <el-tag :type="signed?'success':'info'">{{ signed?'Webhook 签名已配置':'Webhook 兼容模式' }}</el-tag>
        <template v-if="auth.isSuperAdmin">
          <el-button :disabled="busy" @click="send('email')">测试邮件</el-button>
          <el-button :disabled="busy" @click="send('webhook')">测试 Webhook</el-button>
        </template>
      </div></template>
      <el-alert type="info" :closable="false" title="任务完成仅表示队列已处理。以渠道回执判断对端是否接受，SMTP 接受不保证进入收件箱。投递不确定时请先核对对端记录。" />
      <div class="toolbar search">
        <el-input v-model="filter" clearable placeholder="按完整事件编号查询" @clear="load(true)" @keyup.enter="load(true)" style="max-width:350px" />
        <el-button type="primary" @click="load(true)">查询</el-button>
        <el-button @click="filter='';load(true)">全部事件</el-button>
        <el-button @click="load()">刷新</el-button>
      </div>
      <el-table :data="rows">
        <el-table-column label="事件 / 编号" min-width="280">
          <template #default="{row}">
            {{ events[row.event_type] }} {{ row.node_id ? ' #'+row.node_id : '' }}<br>
            <el-link type="primary" @click="filter=row.event_id;load(true)">{{ row.event_id }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="渠道" width="120"><template #default="{row}">
          {{ row.channel==='email'?'邮件':'Webhook' }}<br>第 {{ row.attempt_no }} 次
        </template></el-table-column>
        <el-table-column label="执行任务" min-width="130"><template #default="{row}">
          <el-link v-if="row.job_id" @click="$router.push('/jobs?id='+row.job_id)">#{{ row.job_id }} {{ jobs[row.job_status] || '已清理' }}</el-link>
          <span v-else>—</span>
        </template></el-table-column>
        <el-table-column label="渠道回执" min-width="195"><template #default="{row}">
          <el-tag :type="row.state==='accepted'?'success':row.state==='uncertain'?'warning':row.state==='rejected'?'danger':'info'">{{ states[row.state] }}</el-tag>
          <div>{{ row.detail }}</div>
        </template></el-table-column>
        <el-table-column label="发起人 / 时间" min-width="170"><template #default="{row}">
          {{ row.operator_name }}<br>{{ row.created_at }}
        </template></el-table-column>
        <el-table-column v-if="auth.isSuperAdmin" label="操作" width="88"><template #default="{row}">
          <el-button v-if="row.can_resend" type="danger" link :disabled="busy" @click="send(row.channel,row)">补发</el-button>
        </template></el-table-column>
      </el-table>
      <el-pagination v-if="total>20" v-model:current-page="page" :page-size="20" :total="total" layout="prev,pager,next" @current-change="load()" />
    </el-card>
  </div>
</template>
<style scoped>
.toolbar{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.search{margin:18px 0}
</style>
