import api from '@/lib/axios'
import type { MachineCounter } from '@/api/services'

/** Stationery machine counter readings (Phase 2, P2-2). */

export type ReadingStatus = 'open' | 'ok' | 'needs_review' | 'reviewed'

export interface ReadingFigures {
  actual: number | null
  paid: number
  wastage: number
  internal_use: number
  accounted: number
  unaccounted: number | null
  page_price: string | null
  value: string | null
  status: ReadingStatus
}

export interface MachineReading {
  id: number
  asset_id: number
  reading_date: string
  counter: MachineCounter
  opening: number
  closing: number | null
  internal_use: number
  meter_reset: boolean
  note: string | null
  recorded_by_name: string | null
  reviewed_by_name: string | null
  reviewed_at: string | null
  review_note: string | null
  /** How many times the reading was corrected after it was first saved. */
  edits: number
  figures: ReadingFigures
}

export interface ReadingEdit {
  changed_by_name: string | null
  changed_at: string | null
  before: Partial<Record<'opening' | 'closing' | 'internal_use' | 'meter_reset' | 'note' | 'recorded_by', unknown>>
  after: Partial<Record<'opening' | 'closing' | 'internal_use' | 'meter_reset' | 'note' | 'recorded_by', unknown>>
}

export interface ReadingSheet {
  date: string
  tolerance: number
  can_review: boolean
  machines: Array<{
    asset_id: number
    code: string
    name: string
    location_name: string | null
    counters: Array<{ counter: MachineCounter; label: string; suggested_opening: number | null; reading: MachineReading | null }>
  }>
}

export interface ReadingPayload {
  asset_id: number
  reading_date: string
  counter: MachineCounter
  opening: number
  closing?: number | null
  internal_use?: number
  meter_reset?: boolean
  note?: string | null
}

export interface CounterReport {
  period: { from: string; to: string }
  rows: Array<MachineReading & { code: string; name: string }>
  totals: { actual: number; accounted: number; unaccounted: number; value: string; needs_review: number }
}

export const STATUS_LABELS: Record<ReadingStatus, string> = {
  open: 'Open', ok: 'OK', needs_review: 'Needs review', reviewed: 'Reviewed',
}

export const machineReadingsApi = {
  sheet: (date: string) => api.get<{ data: ReadingSheet }>('/machine-readings', { params: { date } }),
  save: (data: ReadingPayload) => api.post<{ data: MachineReading }>('/machine-readings', data),
  review: (id: number, note: string) => api.post<{ data: MachineReading }>(`/machine-readings/${id}/review`, { note }),
  edits: (id: number) => api.get<{ data: ReadingEdit[] }>(`/machine-readings/${id}/edits`),
  setTolerance: (tolerance: number) => api.put('/machine-readings/tolerance', { tolerance }),
  report: (params: { from: string; to: string }) => api.get<{ data: CounterReport }>('/reports/counters', { params }),
}
