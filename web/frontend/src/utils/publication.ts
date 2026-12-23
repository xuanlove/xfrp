export const options = [
  { bit: 1, label: '连接地址与端口', requires: 0, remove: 3 },
  { bit: 2, label: '客户端连接 Token', requires: 1, remove: 2 },
  { bit: 4, label: 'Dashboard 入口', requires: 0, remove: 12 },
  { bit: 8, label: 'Dashboard 免密登录', requires: 4, remove: 8 },
]

export function updateFields(fields: number, item: typeof options[number], value: boolean) {
  if (value && item.requires && !(fields & item.requires)) return fields
  return value ? fields | item.bit : fields & ~item.remove
}

export function publicDashboard(raw: string) {
  if (!/^https?:\/\//i.test(raw) || raw.includes('\\')) return ''
  try {
    const link = new URL(raw)
    return link.username || link.password ? '' : raw.split(/[?#]/)[0]
  } catch { return '' }
}
