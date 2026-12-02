import type { NodeConfig } from '@/types'

function diff(before: Record<string, unknown>, after: Record<string, unknown>): Record<string, unknown> {
  const patch: Record<string, unknown> = {}
  for (const [key, value] of Object.entries(after)) {
    const previous = before[key]
    if (JSON.stringify(previous) === JSON.stringify(value)) continue
    if (isSection(previous) && isSection(value)) {
      const fields = diff(previous, value)
      if (Object.keys(fields).length) patch[key] = fields
    } else {
      patch[key] = value
    }
  }
  return patch
}

function isSection(value: unknown): value is Record<string, unknown> {
  return value !== null && typeof value === 'object' && !Array.isArray(value)
}

export function changedNodeConfig(before: NodeConfig, after: NodeConfig): NodeConfig {
  return diff({ ...before }, { ...after })
}

export function copyNodeConfig(form: NodeConfig): NodeConfig {
  return JSON.parse(JSON.stringify(form))
}

function overlay(base: Record<string, unknown>, patch: Record<string, unknown>): Record<string, unknown> {
  const result = { ...base }
  for (const [key, value] of Object.entries(patch)) {
    const previous = result[key]
    result[key] = isSection(previous) && isSection(value) ? overlay(previous, value) : value
  }
  return result
}

export function nodeConfigForm(defaults: NodeConfig, config: NodeConfig): NodeConfig & { allowPorts: string } {
  const values = Object.fromEntries(Object.keys(defaults).flatMap((key) => {
    const value = config[key as keyof NodeConfig]
    return value == null ? [] : [[key, value]]
  }))
  const form = overlay({ ...copyNodeConfig(defaults) }, values) as NodeConfig
  const allowPorts = Array.isArray(config.allowPorts)
    ? config.allowPorts.map((port) => port.single ? String(port.single) : [port.start, port.end].join('-')).join(',')
    : config.allowPorts ?? ''
  return { ...form, allowPorts }
}

function fieldPaths(fields: Record<string, unknown>, prefix = ''): string[] {
  return Object.entries(fields).flatMap(([key, value]) => {
    const path = prefix ? prefix + '.' + key : key
    return isSection(value) && Object.keys(value).length ? fieldPaths(value, path) : [path]
  })
}

export function rebaseNodeConfig(
  baseline: NodeConfig, draft: NodeConfig, current: NodeConfig & { allowPorts: string },
) {
  const changes = diff({ ...baseline }, { ...draft })
  const serverFields = fieldPaths(diff({ ...baseline }, { ...current }))
  const draftFields = fieldPaths(changes)
  return {
    form: overlay({ ...copyNodeConfig(current) }, changes) as NodeConfig & { allowPorts: string },
    serverFields,
    overlappingFields: serverFields.filter((server) => draftFields.some((local) =>
      local === server || local.startsWith(server + '.') || server.startsWith(local + '.'),
    )),
  }
}

export function snapshotNodeConfig(form: NodeConfig): NodeConfig {
  const snapshot = copyNodeConfig(form)
  if (typeof snapshot.allowPorts !== 'string') return snapshot
  const text = snapshot.allowPorts.trim()
  snapshot.allowPorts = text === '' ? [] : text.split(',').map((item) => {
    const match = /^(\d+)(?:\s*-\s*(\d+))?$/.exec(item.trim())
    if (!match) throw new Error('端口格式错误，请输入整数端口或端口范围')
    const first = Number(match[1])
    const last = match[2] === undefined ? first : Number(match[2])
    if (first < 1 || last > 65535 || first > last) throw new Error('端口范围须在 1–65535 且起始端口不大于结束端口')
    return match[2] === undefined ? { single: first } : { start: first, end: last }
  })
  return snapshot
}
