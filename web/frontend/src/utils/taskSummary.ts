import type { Job } from '../types/index'

export const outcomes: Record<string, string> = {
  healthy: '健康', degraded: '降级', down: '不可达', unknown: '未知', online: '在线', offline: '离线',
  approved: '已通过', rejected: '已拒绝', skipped: '已跳过', failed: '失败',
}

export function taskSummary(job: Pick<Job, 'type' | 'result' | 'error'>) {
  const r = job.result
  if (!r) return job.error || '—'
  if (job.type === 'notification_delivery') {
    const states: Record<string,string> = { accepted:'对端已接受', rejected:'未接受', uncertain:'投递不确定，禁止自动重发', skipped:'已跳过' }
    return [r.channel === 'email' ? '邮件' : r.channel === 'webhook' ? 'Webhook' : '', states[r.delivery] || '等待回执', r.event_id].filter(Boolean).join(' · ')
  }
  if (job.type === 'notify_audit_result') {
    if (r.delivery === 'uncertain') return '投递不确定，禁止自动重发'
    if (r.delivery === 'started') return '正在投递'
    if (r.delivery === 'skipped') return '已跳过'
    return ['email', 'webhook'].filter(k => typeof r[k] === 'boolean')
      .map(k => (k === 'email' ? '邮件' : 'Webhook') + (r[k] ? '已接受' : '失败')).join(' · ') || '未启用投递渠道'
  }
  if (r.message) return r.message
  if (r.problems != null) return '已检 ' + r.checked + '/' + r.total + ' · 异常 ' + r.problems + ' · 跳过 ' + (r.skipped || 0)
  if (r.refreshed != null) return '已刷新 ' + r.refreshed + '/' + r.total
  if (r.approved != null) return '通过 ' + r.approved + ' · 拒绝 ' + r.rejected + ' · 失败 ' + r.failed
  return outcomes[r.status || r.items?.[0]?.status] || '查看详情'
}
