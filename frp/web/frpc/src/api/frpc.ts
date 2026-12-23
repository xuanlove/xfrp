import { http } from './http'
import type {
  StatusResponse,
  ProxyListResp,
  ProxyDefinition,
  VisitorListResp,
  VisitorDefinition,
} from '../types'

export const getStatus = () => {
  return http.get<StatusResponse>('/api/status')
}

export const getConfig = () => {
  return http.get<string>('/api/config')
}

export const putConfig = (content: string) => {
  return http.put<void>('/api/config', content)
}

export const reloadConfig = () => {
  return http.get<void>('/api/reload')
}

// Config lookup API (any source)
export const getProxyConfig = (name: string) => {
  return http.get<ProxyDefinition>(
    `/api/proxy/${encodeURIComponent(name)}/config`,
  )
}

export const getVisitorConfig = (name: string) => {
  return http.get<VisitorDefinition>(
    `/api/visitor/${encodeURIComponent(name)}/config`,
  )
}

// Store API - Proxies
export const listStoreProxies = () => {
  return http.get<ProxyListResp>('/api/store/proxies')
}

export const getStoreProxy = (name: string) => {
  return http.get<ProxyDefinition>(
    `/api/store/proxies/${encodeURIComponent(name)}`,
  )
}

export const createStoreProxy = (config: ProxyDefinition) => {
  return http.post<ProxyDefinition>('/api/store/proxies', config)
}

export const updateStoreProxy = (name: string, config: ProxyDefinition) => {
  return http.put<ProxyDefinition>(
    `/api/store/proxies/${encodeURIComponent(name)}`,
    config,
  )
}

export const deleteStoreProxy = (name: string) => {
  return http.delete<void>(`/api/store/proxies/${encodeURIComponent(name)}`)
}

// Store API - Visitors
export const listStoreVisitors = () => {
  return http.get<VisitorListResp>('/api/store/visitors')
}

export const getStoreVisitor = (name: string) => {
  return http.get<VisitorDefinition>(
    `/api/store/visitors/${encodeURIComponent(name)}`,
  )
}

export const createStoreVisitor = (config: VisitorDefinition) => {
  return http.post<VisitorDefinition>('/api/store/visitors', config)
}

export const updateStoreVisitor = (
  name: string,
  config: VisitorDefinition,
) => {
  return http.put<VisitorDefinition>(
    `/api/store/visitors/${encodeURIComponent(name)}`,
    config,
  )
}

export const deleteStoreVisitor = (name: string) => {
  return http.delete<void>(`/api/store/visitors/${encodeURIComponent(name)}`)
}

// XFrp quick-config: fetch node config from XFrp backend and apply common section only.
export interface QuickConfigFetchRequest {
  api_base_url: string
  node_id: number
  node_token?: string
  include_token?: boolean
}

export interface QuickConfigNodeInfo {
  id: number
  name: string
  tag: string
  region: string
}

export interface QuickConfigFetchResp {
  changes?: string[]
  format: string
  content: string
  config_json: Record<string, any>
  node: QuickConfigNodeInfo
}

export interface QuickConfigApplyRequest {
  config_json: Record<string, any>
}

export interface QuickState {
  connected: boolean
  address: string
  port: number
  file: string
  backup?: string
  changes?: string[]
  trial?: string
  restore?: string
  reason?: string
  disk: 'unknown' | 'saved' | 'different'
}

export const getQuickState = () => http.get<QuickState>('/api/config/quick', { cache: 'no-store' })
export const confirmQuick = (id: string, restore: boolean) =>
  http.post<QuickState>(restore ? '/api/config/restore' : '/api/config/save', { id })

export interface QuickConfigApplyResp {
  state: QuickState
  applied: boolean
  warnings?: string[]
}

export const fetchQuickConfig = (req: QuickConfigFetchRequest) => {
  return http.post<QuickConfigFetchResp>('/api/config/fetch', req)
}

export const applyQuickConfig = (req: QuickConfigApplyRequest) => {
  return http.post<QuickConfigApplyResp>('/api/config/apply', req)
}
