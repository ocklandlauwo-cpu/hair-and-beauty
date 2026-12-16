import api from '@/lib/axios'
import type { ApiResponse, PaginatedResponse } from '@/types'

/** Vehicle V5: vehicle expenses, incidents and expiry reminders. Money comes back as numbers (shillings). */

type Ref = { id: number; plate_number: string } | null
type DriverRef = { id: number; full_name: string } | null
type UserRef = { id: number; name: string } | null

export type ExpenseCategory = 'maintenance' | 'repair' | 'insurance' | 'fuel' | 'permit' | 'personnel' | 'accident_recovery' | 'transfer' | 'other'

export const EXPENSE_CATEGORIES: { value: ExpenseCategory; label: string }[] = [
  { value: 'maintenance', label: 'Maintenance' },
  { value: 'repair', label: 'Repair' },
  { value: 'insurance', label: 'Insurance' },
  { value: 'fuel', label: 'Fuel' },
  { value: 'permit', label: 'Permit' },
  { value: 'personnel', label: 'Personnel' },
  { value: 'accident_recovery', label: 'Accident recovery' },
  { value: 'transfer', label: 'Transfer' },
  { value: 'other', label: 'Other' },
]

export const categoryLabel = (c: string) => EXPENSE_CATEGORIES.find(x => x.value === c)?.label ?? c

export interface ExpenseRow {
  id: number
  vehicle: Ref
  category: ExpenseCategory
  amount: number
  spent_on: string
  borne_by: 'business' | 'driver'
  driver: DriverRef
  payment_method: string | null
  reference: string | null
  description: string
  recorded_by: UserRef
  voided_at: string | null
  void_reason: string | null
}

export interface ExpenseListResponse extends PaginatedResponse<ExpenseRow> {
  totals: { amount: number; by_category: { category: ExpenseCategory; amount: number; count: number }[] }
}

export interface ExpenseInput {
  vehicle_id: number | null
  category: ExpenseCategory
  amount: number
  spent_on: string
  borne_by: 'business' | 'driver'
  payment_method?: string | null
  reference?: string | null
  description: string
}

export type IncidentType = 'accident' | 'theft' | 'breakdown' | 'repossession' | 'other'
export type InsuranceStatus = 'none' | 'claimed' | 'paid' | 'rejected'

export const INCIDENT_TYPES: { value: IncidentType; label: string; setsStatus?: string }[] = [
  { value: 'accident', label: 'Accident', setsStatus: 'Accident' },
  { value: 'theft', label: 'Theft', setsStatus: 'Stolen' },
  { value: 'breakdown', label: 'Breakdown', setsStatus: 'Maintenance' },
  { value: 'repossession', label: 'Repossession' },
  { value: 'other', label: 'Other' },
]

export const INSURANCE_STATUSES: { value: InsuranceStatus; label: string }[] = [
  { value: 'none', label: 'No claim' },
  { value: 'claimed', label: 'Claimed' },
  { value: 'paid', label: 'Paid' },
  { value: 'rejected', label: 'Rejected' },
]

export interface IncidentRow {
  id: number
  vehicle: (Ref & { status?: string }) | null
  driver: DriverRef
  type: IncidentType
  occurred_on: string
  location: string | null
  description: string
  police_reference: string | null
  authorization_reference: string | null
  estimated_loss: number | null
  insurance_claim_reference: string | null
  insurance_status: InsuranceStatus
  insurance_amount: number | null
  status: 'open' | 'resolved'
  resolution: string | null
  resolved_on: string | null
  resolved_by: UserRef
  reported_by: UserRef
  /** V7: reported by the driver from the portal. */
  reported_by_driver?: DriverRef
  created_at: string | null
}

export interface IncidentDetailsInput {
  location?: string | null
  description?: string
  police_reference?: string | null
  estimated_loss?: number | null
  insurance_claim_reference?: string | null
  insurance_status?: InsuranceStatus
  insurance_amount?: number | null
}

export interface IncidentInput extends IncidentDetailsInput {
  vehicle_id: number
  type: IncidentType
  occurred_on: string
  description: string
  authorization_reference?: string | null
  set_vehicle_status?: boolean
}

export type ReminderKind = 'insurance' | 'road_licence' | 'permit' | 'inspection' | 'service' | 'other'

export const REMINDER_KINDS: { value: ReminderKind; label: string }[] = [
  { value: 'insurance', label: 'Insurance' },
  { value: 'road_licence', label: 'Road licence' },
  { value: 'permit', label: 'Permit' },
  { value: 'inspection', label: 'Inspection' },
  { value: 'service', label: 'Service' },
  { value: 'other', label: 'Other' },
]

export interface ReminderRow {
  id: number
  vehicle: Ref
  kind: ReminderKind
  title: string
  custom_title: string | null
  due_on: string
  days_left: number
  remind_days_before: number
  notes: string | null
  done_at: string | null
  done_by: UserRef
  done_note: string | null
}

export interface DueRow {
  source: 'reminder' | 'licence'
  id: number
  title: string
  kind: string
  vehicle: Ref
  driver: DriverRef
  due_on: string
  days_left: number
}

export interface ReminderInput {
  vehicle_id?: number
  kind?: ReminderKind
  title?: string | null
  due_on?: string
  remind_days_before?: number
  notes?: string | null
}

export const fleetOpsApi = {
  listExpenses: (params: { vehicle_id?: number; category?: string; from?: string; to?: string; include_voided?: 1; page?: number } = {}) =>
    api.get<ExpenseListResponse>('/vehicle-expenses', { params }),
  createExpense: (body: ExpenseInput) => api.post<ApiResponse<ExpenseRow>>('/vehicle-expenses', body),
  voidExpense: (id: number, reason: string) => api.post<ApiResponse<ExpenseRow>>(`/vehicle-expenses/${id}/void`, { reason }),

  listIncidents: (params: { vehicle_id?: number; status?: 'open' | 'resolved'; type?: IncidentType; page?: number } = {}) =>
    api.get<PaginatedResponse<IncidentRow>>('/vehicle-incidents', { params }),
  createIncident: (body: IncidentInput) => api.post<ApiResponse<IncidentRow>>('/vehicle-incidents', body),
  updateIncident: (id: number, body: IncidentDetailsInput) => api.patch<ApiResponse<IncidentRow>>(`/vehicle-incidents/${id}`, body),
  resolveIncident: (id: number, body: { resolution: string; resolved_on: string }) =>
    api.post<ApiResponse<IncidentRow>>(`/vehicle-incidents/${id}/resolve`, body),

  listReminders: (params: { vehicle_id?: number; state?: 'open' | 'done' | 'all' } = {}) =>
    api.get<ApiResponse<ReminderRow[]>>('/fleet-reminders', { params }),
  dueReminders: () => api.get<ApiResponse<DueRow[]>>('/fleet-reminders/due'),
  createReminder: (body: ReminderInput) => api.post<ApiResponse<ReminderRow>>('/fleet-reminders', body),
  updateReminder: (id: number, body: ReminderInput) => api.patch<ApiResponse<ReminderRow>>(`/fleet-reminders/${id}`, body),
  doneReminder: (id: number, body: { note?: string | null; next_due_on?: string | null }) =>
    api.post<{ data: ReminderRow; next: ReminderRow | null }>(`/fleet-reminders/${id}/done`, body),
  deleteReminder: (id: number) => api.delete<void>(`/fleet-reminders/${id}`),
}
