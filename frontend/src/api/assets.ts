import api from '@/lib/axios'

/** Stationery equipment register (Phase 2, P2-1). */

export type AssetKind =
  | 'photocopier' | 'printer' | 'binding_machine' | 'laminator' | 'scanner'
  | 'camera' | 'computer' | 'ups' | 'paper_cutter' | 'other'
export type AssetStatus = 'in_use' | 'under_repair' | 'retired'
export type MaintenanceKind = 'service' | 'repair' | 'part' | 'battery'

export const ASSET_KIND_LABELS: Record<AssetKind, string> = {
  photocopier: 'Photocopier', printer: 'Printer', binding_machine: 'Binding machine', laminator: 'Laminator',
  scanner: 'Scanner', camera: 'Camera', computer: 'Computer', ups: 'UPS', paper_cutter: 'Paper cutter', other: 'Other',
}
export const ASSET_STATUS_LABELS: Record<AssetStatus, string> = { in_use: 'In use', under_repair: 'Under repair', retired: 'Retired' }
export const MAINTENANCE_KIND_LABELS: Record<MaintenanceKind, string> = { service: 'Service', repair: 'Repair', part: 'Part replaced', battery: 'Battery' }

export interface Asset {
  id: number
  location_id: number
  location_name: string | null
  code: string
  name: string
  kind: AssetKind
  kind_label: string
  serial_number: string | null
  purchase_date: string
  cost: string
  residual_value: string
  useful_life_months: number
  warranty_expires_on: string | null
  status: AssetStatus
  retired_on: string | null
  has_bw_counter: boolean
  has_colour_counter: boolean
  notes: string | null
  book_value: string
  next_due_on: string | null
  /** Next maintenance within 7 days or past (never for a retired asset). */
  maintenance_due: boolean
}

export interface MaintenanceEntry {
  id: number
  maintenance_date: string
  kind: MaintenanceKind
  kind_label: string
  description: string
  cost: string
  next_due_on: string | null
  expense_id: number | null
  recorded_by_name: string | null
}

export interface AssetDetail extends Asset {
  maintenance: MaintenanceEntry[]
}

export interface AssetPayload {
  location_id: number
  code: string
  name: string
  kind: AssetKind
  serial_number?: string | null
  purchase_date: string
  cost: number
  residual_value?: number
  useful_life_months: number
  warranty_expires_on?: string | null
  status?: AssetStatus
  has_bw_counter?: boolean
  has_colour_counter?: boolean
  notes?: string | null
}

export interface MaintenancePayload {
  maintenance_date: string
  kind: MaintenanceKind
  description: string
  cost?: number
  next_due_on?: string
}

export const assetsApi = {
  list: () => api.get<{ data: Asset[] }>('/assets'),
  show: (id: number) => api.get<{ data: AssetDetail }>(`/assets/${id}`),
  create: (data: AssetPayload) => api.post<{ data: Asset }>('/assets', data),
  update: (id: number, data: Partial<AssetPayload>) => api.put<{ data: Asset }>(`/assets/${id}`, data),
  addMaintenance: (id: number, data: MaintenancePayload) => api.post(`/assets/${id}/maintenance`, data),
}
