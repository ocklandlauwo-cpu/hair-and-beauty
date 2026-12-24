import api from '@/lib/axios'

/** Employee performance (stationery P3-3), owner only. */
export interface PerformanceRow {
  user_id: number
  name: string
  role: string
  is_active: boolean
  sales_count: number
  sales_value: string
  service_lines: number
  service_units: number
  orders_completed: number
  orders_value: string
  assigned_done: number
  assigned_late: number
  wastage_entries: number
  wastage_cost: string
  readings: number
  unaccounted_pages: number
  /** Null without attendance.view_all, or when the business has attendance off. */
  days_present: number | null
  hours: string | null
}

export interface PerformanceReport {
  period: { from: string; to: string }
  /** Whether the attendance figures are included. */
  attendance: boolean
  rows: PerformanceRow[]
  totals: Omit<PerformanceRow, 'user_id' | 'name' | 'role' | 'is_active'>
}

export const performanceApi = {
  get: (params: { from: string; to: string; location_id?: number }) =>
    api.get<{ data: PerformanceReport }>('/reports/performance', { params }),
}
