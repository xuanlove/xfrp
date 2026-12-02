import { deepStrictEqual, throws } from 'node:assert/strict'
import { test } from 'node:test'
import { changedNodeConfig, nodeConfigForm, rebaseNodeConfig, snapshotNodeConfig } from '../src/utils/nodeConfig.ts'

test('editing a proxy limit does not send unmanaged Dashboard defaults', () => {
  const before = { webServer: { addr: '', port: 7500 }, maxPortsPerClient: 0, allowPorts: '' }
  deepStrictEqual(changedNodeConfig(before, { ...before, maxPortsPerClient: 5 }), {
    maxPortsPerClient: 5,
  })
  deepStrictEqual(changedNodeConfig(before, { ...before, webServer: { ...before.webServer, port: 7600 } }), {
    webServer: { port: 7600 },
  })
})

test('port ranges are converted only after full validation', () => {
  deepStrictEqual(snapshotNodeConfig({ allowPorts: '8000, 8100 - 8110' }), {
    allowPorts: [{ single: 8000 }, { start: 8100, end: 8110 }],
  })
  deepStrictEqual(snapshotNodeConfig({ allowPorts: '' }), { allowPorts: [] })
  for (const value of ['8000abc', '8100.5', '8100-8110-8120', ' , ', '8000,,8100', '65536']) {
    throws(() => snapshotNodeConfig({ allowPorts: value }), /端口/)
  }
})

test('rebasing retains unsaved fields and identifies competing edits', () => {
  const defaults = { webServer: { port: 7500, user: '' }, maxPortsPerClient: 0, allowPorts: '', vhostHTTPPort: 0 }
  const initial = nodeConfigForm(defaults, { webServer: { user: 'original' }, vhostHTTPPort: 8080 })
  const draft = { ...initial, webServer: { ...initial.webServer, user: 'draft' }, maxPortsPerClient: 4 }
  const recovered = nodeConfigForm(defaults, { webServer: { user: 'saved', port: 7600 }, vhostHTTPPort: null })
  const rebased = rebaseNodeConfig(initial, draft, recovered)
  deepStrictEqual(rebased.overlappingFields, ['webServer.user'])
  deepStrictEqual(rebased.serverFields, ['webServer.port', 'webServer.user', 'vhostHTTPPort'])
  deepStrictEqual(changedNodeConfig(recovered, rebased.form), { webServer: { user: 'draft' }, maxPortsPerClient: 4 })
  deepStrictEqual(rebased.form.webServer, { port: 7600, user: 'draft' })
})
