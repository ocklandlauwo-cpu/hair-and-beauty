import api from '@/lib/axios'
import type { ApiResponse, PaginatedResponse } from '@/types'

/** Vehicle V2 rent: agreements, terms, corrections and payments. Money comes back as numbers (shillings). */

export type RentFrequency = 'daily' | 'weekly' | 'monthly'
export type AgreementStatus = 'active' | 'ended' | 'completed' | 'cancelled'
export type AgreementKind = 'rent' | 'rent_to_own'

/** Rent-to-own progress (null on plain rent). */
export interface ContractInfo {
  total: number
  purchase_deposit: number
  cash_value: number | null
  remaining: number
  overpaid: number
  paid_off: boolean
  expected_payoff_on: string | null
}
export type PeriodStatus = 'paid' | 'partial' | 'unpaid' | 'paused' | 'current'

export interface RentTerm {
  amount: number
  frequency: RentFrequency
  due_weekday: number | null
  /** Monthly rent: the day of the month it is due (the month's last day when past it). Absent from an older backend. */
  due_day?: number | null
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
  kind: AgreementKind
  contract: ContractInfo | null
}

export interface RentTotals {
  arrears: number
  ahead: number
  arrears_from_ended: number
  drivers_behind: number
  pending_amount: number
  pending_count: number
  /** V4: suspension requests waiting for a decision (whole business). */
  pending_suspensions: number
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
  status?: 'active' | 'ended' | 'completed' | 'cancelled' | 'all'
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

export type SuspensionReason = 'illness' | 'accident' | 'breakdown' | 'other'
export type SuspensionStatus = 'pending' | 'approved' | 'rejected' | 'cancelled'

export const SUSPENSION_REASONS: { value: SuspensionReason; label: string }[] = [
  { value: 'illness', label: 'Illness' },
  { value: 'accident', label: 'Accident' },
  { value: 'breakdown', label: 'Breakdown' },
  { value: 'other', label: 'Other' },
]

type UserRef = { id: number; name: string } | null

export interface RentSuspensionRow {
  id: number
  rental_agreement_id: number
  reason: SuspensionReason
  starts_on: string
  ends_on: string
  days: number
  notes: string | null
  status: SuspensionStatus
  requested_by: UserRef
  /** V7: sent by the driver from the portal. */
  requested_by_driver?: { id: number; full_name: string } | null
  decided_by: UserRef
  decided_at: string | null
  decision_note: string | null
  cancelled_by: UserRef
  cancelled_at: string | null
  cancel_reason: string | null
  created_at: string | null
}

export interface VehicleChangeRow {
  id: number
  changed_on: string
  from_vehicle: { id: number; plate_number: string } | null
  to_vehicle: { id: number; plate_number: string } | null
  reason: string
  changed_by: UserRef
}

export interface MethodTotal { method: string; name: string; count: number; amount: number }

export interface ReconciliationRow {
  id: number
  from: string
  to: string
  expected: number
  collected: number
  by_method: MethodTotal[]
  counted: Record<string, number | null>
  counted_total: number
  pending_amount: number
  notes: string | null
  closed_by: UserRef
  closed_at: string | null
  reopened_by: UserRef
  reopened_at: string | null
  reopen_reason: string | null
}

export interface ReconciliationReport {
  from: string
  to: string
  expected: number
  collected: number
  by_method: MethodTotal[]
  pending: { count: number; amount: number }
  voided: { count: number; amount: number }
  difference: number
  closed: ReconciliationRow | null
  overlaps: ReconciliationRow[]
}

export interface DepositSettlement {
  outcome: 'refunded' | 'deducted' | 'forfeited'
  refunded: number
  deducted: number
  reason: string | null
  settled_on: string
  by: string | null
}

export type ContractVersionStatus = 'issued' | 'approved' | 'superseded'

/** The latest issued contract version of an agreement (FR-06). */
export interface ContractVersionSummary {
  id: number
  version: number
  status: ContractVersionStatus
  signed: boolean
  approved_at: string | null
  approved_by: string | null
}

export interface ContractVersion extends ContractVersionSummary {
  issued_at: string | null
  issued_by: string | null
  documents: { id: number; kind: string; original_name: string; mime: string; size_bytes: number; created_at: string | null }[]
}

export interface RentAgreementDetail extends RentRow {
  deposit_amount: number
  notes: string | null
  /** Absent from an older backend; null when no contract version was issued. */
  contract_version?: ContractVersionSummary | null
  /** Set when the agreement was cancelled as entered by mistake (absent from an older backend). */
  cancellation?: { cancelled_at: string | null; reason: string | null; by: string | null } | null
  /** SRS decision 8: how the security deposit was settled; null until settled (absent from an older backend). */
  deposit_settlement?: DepositSettlement | null
  assignment: { id: number; starts_on: string; ends_on: string | null } | null
  terms: RentTermRow[]
  corrections: RentCorrectionRow[]
  schedule: RentPeriod[]
  payments: RentPaymentRow[]
  suspensions: RentSuspensionRow[]
  vehicle_changes: VehicleChangeRow[]
  /** Set when ownership was transferred (status completed). */
  transfer: { transferred_on: string; reference: string; notes: string | null; by: { id: number; name: string | null } | null } | null
}

/** The rent terms a form collects; `due_weekday` only for weekly rent, `due_day` only for monthly. */
export interface RentTermsInput {
  frequency: RentFrequency
  amount: number
  kind?: AgreementKind
  contract_total?: number
  purchase_deposit?: number
  cash_value?: number | null
  due_weekday?: number | null
  due_day?: number | null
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
  terms?: ({ id: number } & Partial<{ amount: number; frequency: RentFrequency; due_weekday: number | null; due_day: number | null; grace_days: number }>)[]
  contract_total?: number
  purchase_deposit?: number
  cash_value?: number | null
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
  /** The printable contract (A4 PDF): the agreement's facts and the business's own terms. */
  contractPdf: (id: number) => api.get<Blob>(`/rental-agreements/${id}/contract`, { responseType: 'blob' }),
  /** Issued contract versions, newest first. */
  listContracts: (agreementId: number) => api.get<ApiResponse<ContractVersion[]>>(`/rental-agreements/${agreementId}/contracts`),
  /** Cancels an agreement entered by mistake: its payments must be voided or rejected first. */
  cancelAgreement: (agreementId: number, reason: string) =>
    api.post<ApiResponse<RentAgreementDetail>>(`/rental-agreements/${agreementId}/cancel`, { reason }),
  settleDeposit: (agreementId: number, data: { refunded: number; reason?: string | null; settled_on: string }) =>
    api.post<ApiResponse<RentAgreementDetail>>(`/rental-agreements/${agreementId}/deposit-settlement`, data),
  issueContract: (agreementId: number) => api.post<ApiResponse<ContractVersion>>(`/rental-agreements/${agreementId}/contracts`),
  contractVersionPdf: (contractId: number) => api.get<Blob>(`/rental-contracts/${contractId}/pdf`, { responseType: 'blob' }),
  approveContract: (contractId: number) => api.post<ApiResponse<ContractVersion>>(`/rental-contracts/${contractId}/approve`),
  smsUsage: () => api.get<ApiResponse<{ left: number; enabled: boolean }>>('/sms/usage'),
  // V4
  createSuspension: (agreementId: number, body: { reason: SuspensionReason; starts_on: string; ends_on: string; notes?: string | null }) =>
    api.post<ApiResponse<RentSuspensionRow>>(`/rental-agreements/${agreementId}/suspensions`, body),
  approveSuspension: (id: number) => api.post<ApiResponse<RentSuspensionRow>>(`/rent-suspensions/${id}/approve`),
  rejectSuspension: (id: number, note: string) => api.post<ApiResponse<RentSuspensionRow>>(`/rent-suspensions/${id}/reject`, { note }),
  cancelSuspension: (id: number, reason: string) => api.post<ApiResponse<RentSuspensionRow>>(`/rent-suspensions/${id}/cancel`, { reason }),
  transferOwnership: (agreementId: number, body: { transferred_on: string; reference: string; notes?: string | null }) =>
    api.post<ApiResponse<RentAgreementRecord>>(`/rental-agreements/${agreementId}/transfer`, body),
  replaceVehicle: (agreementId: number, body: { vehicle_id: number; changed_on: string; reason: string }) =>
    api.post<ApiResponse<RentAgreementRecord>>(`/rental-agreements/${agreementId}/replace-vehicle`, body),
  reconciliationReport: (from: string, to: string) => api.get<ApiResponse<ReconciliationReport>>('/rent-reconciliation', { params: { from, to } }),
  listReconciliations: () => api.get<ApiResponse<ReconciliationRow[]>>('/rent-reconciliations'),
  closeReconciliation: (body: { from: string; to: string; counted: Record<string, number | null>; notes?: string | null }) =>
    api.post<ApiResponse<ReconciliationRow>>('/rent-reconciliations', body),
  reopenReconciliation: (id: number, reason: string) => api.post<ApiResponse<ReconciliationRow>>(`/rent-reconciliations/${id}/reopen`, { reason }),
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

/** Days of the month for monthly rent; 29-31 fall on the last day of shorter months. */
export const MONTH_DAYS: { value: number; label: string }[] = Array.from({ length: 31 }, (_, i) => ({
  value: i + 1,
  label: i + 1 > 28 ? `${i + 1} (or the last day)` : String(i + 1),
}))

/** Today's date in the business time zone (Dar es Salaam), as the backend compares dates. */
export function darToday(): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Dar_es_Salaam', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
}

export function fmtMoney(value: number | null | undefined): string {
  if (value === null || value === undefined) return '—'
  return Math.round(value).toLocaleString('en-US')
}

/** "70,000 / week (Sat)", "15,000 / day" or "300,000 / month (day 15)". */
export function fmtRent(term: Pick<RentTerm, 'amount' | 'frequency' | 'due_weekday' | 'due_day'> | null): string {
  if (!term) return '—'
  if (term.frequency === 'daily') return `${fmtMoney(term.amount)} / day`
  if (term.frequency === 'monthly') return `${fmtMoney(term.amount)} / month${term.due_day ? ` (day ${term.due_day})` : ''}`
  const day = WEEKDAYS.find(w => w.value === term.due_weekday)?.short
  return `${fmtMoney(term.amount)} / week${day ? ` (${day})` : ''}`
}

/** Field errors of a 422 as `{field: firstMessage}`, or null when the error is not a validation error. */
export function fieldErrorsOf(err: unknown): Record<string, string> | null {
  const errors = (err as { response?: { data?: { errors?: Record<string, string[]> } } })?.response?.data?.errors
  return errors ? Object.fromEntries(Object.entries(errors).map(([k, v]) => [k, v[0]])) : null
}
