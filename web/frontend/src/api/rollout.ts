import { http } from './http'

export interface PortRange { start?: number; end?: number; single?: number }
export interface Target {
  id: number
  name: string
  base: number
  target?: number
  rollback_version?: number
  batch: number
  status: string
  direction: string
  message: string
  probe?: string
  online?: number
  before?: PortRange[]
  after: PortRange[]
  affected?: { name: string; port: number; type: string }[]
  events: { at: string; operator: string; message: string; version?: number; direction: string }[]
}
export interface Plan {
  id: number
  author: string
  created_at: string
  title: string
  state: string
  batch: number
  revision: number
  job_id?: number
  job_status?: string
  items: Target[]
  current?: number
  resumable: boolean
}
export interface Catalog {
  nodes: { id: number; name: string; region: string }[]
  groups: { id: number; name: string; node_ids: number[] }[]
  plans: Pick<Plan, 'id' | 'title' | 'state' | 'author' | 'created_at'>[]
  total: number
}

const root = '/admin/rollouts'
export const catalog = (page: number) => http.get<Catalog>(root, { page })
export const detail = (id: number) => http.get<Plan>(root + '/' + id)
export const preview = (data: { title: string; allowPorts: string; node_ids: number[]; batch_size: number; group_id?: number }) =>
  http.post<Plan>(root, data)
export const act = (id: number, revision: number, action: string, params: Record<string, unknown>) =>
  http.post<Plan>(root + '/' + id + '/actions', { revision, action, ...params })
export const createGroup = (name: string, node_ids: number[]) =>
  http.post<{ id: number }>(root + '/groups', { name, node_ids })
export const removeGroup = (id: number) => http.delete(root + '/groups/' + id)
