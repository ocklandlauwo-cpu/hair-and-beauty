import api from '@/lib/axios'
import type { ApiResponse, PaginatedResponse } from '@/types'

/** Vehicle V2 rent: agreements, terms, corrections and payments. Money comes back as numbers (shillings). */

export type RentFrequency = 'daily' | 'weekly'
export type AgreementStatus = 'active' | 'ended'
export type PeriodStatus = 'paid' | 'partial' | 'unpaid' | 'paused' | 'current'

export interface RentTerm {
  amount: number
  frequency: RentFrequency
  due_weekday: number | null
  grace_days: number
}

export interface RentRow {
  id: number
  status: AgreementStatus
  starts_on: string
  ends_on: string | null
  driver: { id: number; full_name: string; phone: string | null } | null
  vehicle: { id: number; plate_number: string } | null
  current_term: RentTerm | null
  due_to_date: number
  paid: number
  arrears: number
  ahead: number
  days_overdue: number
  /** V3: payments waiting for approval (they do not count yet). */
  pending: number
  pending_count: number
}

export interface RentTotals {
  arrears: number
  ahead: number
  arrears_from_ended: number
  drivers_behind: number
  pending_amount: number
  pending_count: number
}

export interface AssignmentWithoutAgreement {
  assignment_id: number
  vehicle: { id: number; plate_number: string } | null
  driver: { id: number; full_name: string } | null
  starts_on: string
}

export interface RentListResponse {
  data: RentRow[]
  totals: RentTotals
  without_agreement: AssignmentWithoutAgreement[]
}

export interface RentListParams {
  status?: 'active' | 'ended' | 'all'
  behind?: 1
  search?: string
  driver_id?: number
  vehicle_id?: number
}

export interface RentPeriod {
  term_id: number
  start: string
  end: string
  due_on: string
  days: number
  paused_days: number
  due: number
  paid: number
  status: PeriodStatus
  grace_days: number
}

export interface RentTermRow extends RentTerm {
  id: number
  effective_from: string
  can_delete: boolean
}

export interface RentCorrectionRow {
  field: string
  old_value: string | null
  new_value: string | null
  reason: string
  corrected_by: { id: number; name: string } | null
  created_at: string | null
  rental_term_id: number | null
}

export type PaymentStatus = 'pending' | 'approved' | 'rejected'

export interface RentPaymentRow {
  id: number
  rental_agreement_id: number
  driver: { id: number; full_name: string } | null
  vehicle: { id: number; plate_number: string } | null
  amount: number
  paid_on: string
  payment_method: string
  reference: string | null
  notes: string | null
  recorded_by: { id: number; name: string } | null
  status: PaymentStatus
  receipt_no: string | null
  approved_by: { id: number; name: string } | null
  approved_at: string | null
  rejected_by: { id: number; name: string } | null
  rejected_at: string | null
  reject_reason: string | null
  arrears_after: number | null
  credit_after: number | null
  /** The newest payment SMS to the driver, if one was attempted. */
  sms: { status: 'pending' | 'sent' | 'failed' | 'skipped'; error: string | null } | null
  voided_at: string | null
  void_reason: string | null
}

/** Record / approve / resend answers: the row plus why the SMS did not go (null when it did, or SMS is off). */
export interface PaymentActionResponse {
  data: RentPaymentRow
  sms_notice?: string | null
}

export interface RentAgreementDetail extends RentRow {
  deposit_amount: number
  notes: string | null
  assignment: { id: number; starts_on: string; ends_on: string | null } | null
  terms: RentTermRow[]
  corrections: RentCorrectionRow[]
  schedule: RentPeriod[]
  payments: RentPaymentRow[]
}

/** The rent terms a form collects; `due_weekday` only for weekly rent. */
export interface RentTermsInput {
  frequency: RentFrequency
  amount: number
  due_weekday?: number | null
  grace_days?: number | null
}

export interface CreateAgreementInput extends RentTermsInput {
  vehicle_assignment_id: number
  starts_on: string
  deposit_amount?: number | null
  notes?: string | null
}

export interface CorrectionInput {
  reason: string
  starts_on?: string
  terms?: ({ id: number } & Partial<{ amount: number; frequency: RentFrequency; due_weekday: number | null; grace_days: number }>)[]
}

export interface RecordPaymentInput {
  rental_agreement_id: number
  amount: number
  paid_on: string
  payment_method: string
  reference?: string | null
  notes?: string | null
}

/** Agreement as returned by create/change/correct (the plain record, not the ledger). */
export interface RentAgreementRecord {
  id: number
  vehicle_assignment_id: number
  starts_on: string
  ends_on: string | null
  status: AgreementStatus
  deposit_amount: number
  notes: string | null
}

export const rentApi = {
  listAgreements: (params: RentListParams = {}) => api.get<RentListResponse>('/rental-agreements', { params }),
  getAgreement: (id: number) => api.get<ApiResponse<RentAgreementDetail>>(`/rental-agreements/${id}`),
  createAgreement: (body: CreateAgreementInput) => api.post<ApiResponse<RentAgreementRecord>>('/rental-agreements', body),
  updateAgreement: (id: number, body: { deposit_amount?: number; notes?: string | null }) =>
    api.patch<ApiResponse<RentAgreementRecord>>(`/rental-agreements/${id}`, body),
  previewTerms: (id: number, effective_from: string) =>
    api.get<ApiResponse<{ effective_from: string }>>(`/rental-agreements/${id}/terms/preview`, { params: { effective_from } }),
  changeRent: (id: number, body: RentTermsInput & { effective_from: string }) =>
    api.post<ApiResponse<RentAgreementRecord>>(`/rental-agreements/${id}/terms`, body),
  deleteTerm: (id: number, termId: number) => api.delete<ApiResponse<RentAgreementRecord>>(`/rental-agreements/${id}/terms/${termId}`),
  correctAgreement: (id: number, body: CorrectionInput) =>
    api.post<ApiResponse<RentAgreementRecord>>(`/rental-agreements/${id}/corrections`, body),
  listPayments: (params: { rental_agreement_id?: number; driver_id?: number; include_voided?: 1; status?: PaymentStatus; page?: number } = {}) =>
    api.get<PaginatedResponse<RentPaymentRow>>('/rent-payments', { params }),
  recordPayment: (body: RecordPaymentInput) => api.post<PaymentActionResponse>('/rent-payments', body),
  voidPayment: (id: number, reason: string) => api.post<ApiResponse<RentPaymentRow>>(`/rent-payments/${id}/void`, { reason }),
  approvePayment: (id: number) => api.post<PaymentActionResponse>(`/rent-payments/${id}/approve`),
  rejectPayment: (id: number, reason: string) => api.post<ApiResponse<RentPaymentRow>>(`/rent-payments/${id}/reject`, { reason }),
  resendPaymentSms: (id: number) => api.post<PaymentActionResponse>(`/rent-payments/${id}/sms`),
  /** The receipt PDF (approved payments only), fetched with the session so it can open in a new tab. */
  receiptPdf: (id: number) => api.get<Blob>(`/rent-payments/${id}/receipt`, { responseType: 'blob' }),
  smsUsage: () => api.get<ApiResponse<{ left: number; enabled: boolean }>>('/sms/usage'),
}

export const WEEKDAYS: { value: number; short: string; long: string }[] = [
  { value: 1, short: 'Mon', long: 'Monday' },
  { value: 2, short: 'Tue', long: 'Tuesday' },
  { value: 3, short: 'Wed', long: 'Wednesday' },
  { value: 4, short: 'Thu', long: 'Thursday' },
  { value: 5, short: 'Fri', long: 'Friday' },
  { value: 6, short: 'Sat', long: 'Saturday' },
  { value: 7, short: 'Sun', long: 'Sunday' },
]

/** Today's date in the business time zone (Dar es Salaam), as the backend compares dates. */
export function darToday(): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Dar_es_Salaam', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
}

export function fmtMoney(value: number | null | undefined): string {
  if (value === null || value === undefined) return '—'
  return Math.round(value).toLocaleString('en-US')
}

/** "70,000 / week (Sat)" or "15,000 / day". */
export function fmtRent(term: Pick<RentTerm, 'amount' | 'frequency' | 'due_weekday'> | null): string {
  if (!term) return '—'
  if (term.frequency === 'daily') return `${fmtMoney(term.amount)} / day`
  const day = WEEKDAYS.find(w => w.value === term.due_weekday)?.short
  return `${fmtMoney(term.amount)} / week${day ? ` (${day})` : ''}`
}

/** Field errors of a 422 as `{field: firstMessage}`, or null when the error is not a validation error. */
export function fieldErrorsOf(err: unknown): Record<string, string> | null {
  const errors = (err as { response?: { data?: { errors?: Record<string, string[]> } } })?.response?.data?.errors
  return errors ? Object.fromEntries(Object.entries(errors).map(([k, v]) => [k, v[0]])) : null
}
