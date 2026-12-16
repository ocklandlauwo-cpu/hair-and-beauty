import api from '@/lib/axios'
import type { ApiResponse } from '@/types'
import type { VehicleStatus } from '@/api/fleet'

/** Vehicle V6: dashboard and reports. Money comes back as numbers (shillings). */

export interface DashboardVehicleRow {
  vehicle: { id: number; plate_number: string; status: VehicleStatus } | null
  collected: number
  expenses: number
  net: number
  arrears: number
}

export interface VehicleDashboard {
  period: { from: string; to: string }
  fleet: { by_status: Record<VehicleStatus, number>; vehicles: number; active_drivers: number; without_driver: number }
  money: { expected: number; collected: number; arrears: number; pending_amount: number; remaining_to_own?: number } | null
  spending: { expenses: number } | null
  surplus: number | null
  trend: { month: string; collected: number | null; expenses: number | null }[]
  vehicles: DashboardVehicleRow[] | null
  todo: { reminders_due: number | null; open_incidents: number | null; pending_payments: number | null; pending_suspensions: number | null }
}

export type ReportKey = 'collections' | 'arrears' | 'expenses' | 'profitability' | 'driver-statement' | 'rent-to-own'
export type ColumnType = 'text' | 'date' | 'money' | 'int'

export interface ReportData {
  title: string
  subtitle: string
  period: { from: string; to: string }
  columns: { key: string; label: string; type: ColumnType }[]
  rows: Record<string, string | number | null>[]
  totals: Record<string, number>
}

export interface ReportParams { from?: string; to?: string; vehicle_id?: number; driver_id?: number }

export const fleetReportsApi = {
  dashboard: (params: { from?: string; to?: string } = {}) => api.get<ApiResponse<VehicleDashboard>>('/vehicle-dashboard', { params }),
  report: (key: ReportKey, params: ReportParams) => api.get<ApiResponse<ReportData>>(`/vehicle-reports/${key}`, { params }),
  download: (key: ReportKey, params: ReportParams, format: 'csv' | 'pdf') =>
    api.get<Blob>(`/vehicle-reports/${key}`, { params: { ...params, format }, responseType: 'blob' }),
}
