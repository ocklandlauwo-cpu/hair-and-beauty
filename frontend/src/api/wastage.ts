import api from '@/lib/axios'
import type { MachineCounter } from '@/api/services'

/** Stationery wastage (Phase 2, P2-3): recorded by staff, approved by the owner. */

export type WastageReason =
  | 'printing_error' | 'paper_jam' | 'colour_error' | 'damaged_spiral' | 'damaged_pouch'
  | 'test_print' | 'cancelled_job' | 'internal_use' | 'other'
export type WastageStatus = 'pending' | 'approved' | 'rejected' | 'reversed'

export const WASTAGE_REASONS: Record<WastageReason, string> = {
  printing_error: 'Printing error', paper_jam: 'Paper jam', colour_error: 'Colour error',
  damaged_spiral: 'Damaged spiral', damaged_pouch: 'Damaged pouch', test_print: 'Test print',
  cancelled_job: 'Cancelled job', internal_use: 'Internal use', other: 'Other',
}
export const WASTAGE_STATUS_LABELS: Record<WastageStatus, string> = {
  pending: 'Pending', approved: 'Approved', rejected: 'Rejected', reversed: 'Reversed',
}

export interface WastageEntry {
  id: number
  location_id: number
  location_name: string | null
  entry_date: string
  reason: WastageReason
  reason_label: string
  note: string | null
  responsible_name: string | null
  asset_code: string | null
  counter: MachineCounter | null
  pages: number
  status: WastageStatus
  recorded_by_name: string | null
  decided_by_name: string | null
  decided_at: string | null
  decision_note: string | null
  reverse_note: string | null
  /** Only for wastage.approve. */
  total_cost: string | null
  lines: Array<{ product_id: number; product_name: string; unit: string | null; quantity: string; unit_cost: string | null }>
}

export interface WastagePayload {
  location_id?: number
  entry_date: string
  reason: WastageReason
  note?: string | null
  responsible_user_id?: number | null
  asset_id?: number | null
  counter?: MachineCounter | null
  pages?: number | null
  lines: Array<{ product_id: number; quantity: number }>
}

interface Group { label: string; entries: number; cost: string }
export interface WastageReport {
  period: { from: string; to: string }
  by_reason: Group[]
  by_material: Array<{ label: string; unit: string | null; quantity: string; cost: string }>
  by_employee: Group[]
  by_machine: Group[]
  total_cost: string
  entries: number
}

export const wastageApi = {
  list: (params?: { status?: WastageStatus }) => api.get<{ data: WastageEntry[] }>('/wastage', { params }),
  record: (data: WastagePayload) => api.post<{ data: WastageEntry }>('/wastage', data),
  approve: (id: number, note?: string) => api.post<{ data: WastageEntry }>(`/wastage/${id}/approve`, { note }),
  reject: (id: number, note: string) => api.post<{ data: WastageEntry }>(`/wastage/${id}/reject`, { note }),
  reverse: (id: number, note: string) => api.post<{ data: WastageEntry }>(`/wastage/${id}/reverse`, { note }),
  report: (params: { from: string; to: string }) => api.get<{ data: WastageReport }>('/reports/wastage', { params }),
}
