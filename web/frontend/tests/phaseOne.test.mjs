import { test } from 'node:test'
import { strictEqual, match } from 'node:assert/strict'
import { options, publicDashboard, updateFields } from '../src/utils/publication.ts'
import { taskSummary } from '../src/utils/taskSummary.ts'

test('turning off a public entry also revokes its dependent permission', () => {
  const [address, token, dashboard, login] = options
  strictEqual(updateFields(0, token, true), 0)
  strictEqual(updateFields(0, login, true), 0)
  strictEqual(updateFields(15, address, false), 12)
  strictEqual(updateFields(15, dashboard, false), 3)
  strictEqual(updateFields(12, address, true), 13)
  strictEqual(updateFields(3, dashboard, true), 7)
})

test('visitor preview never republishes inline credentials or original query tokens', () => {
  strictEqual(publicDashboard('https://panel.invalid/ui?token=a#other'), 'https://panel.invalid/ui')
  strictEqual(publicDashboard('https://a:b@panel.invalid/ui'), '')
  strictEqual(publicDashboard('ftp://panel.invalid/'), '')
  strictEqual(publicDashboard('not a url'), '')
})

test('completed queue item and uncertain delivery stay distinct', () => {
  const type = 'notify_audit_result'
  match(taskSummary({ type, result: { delivery: 'uncertain' } }), /投递不确定/)
  match(taskSummary({ type, result: { email: true, webhook: false } }), /邮件已接受.*Webhook失败/)
  match(taskSummary({ type: 'node_health_check_batch', result: { total: 10, checked: 10, problems: 2 } }), /10\/10.*异常 2/)
})
