import api from '@/lib/axios'
import type { SmsUsage } from '@/api/sms'
import type { AccessStatus, ApiResponse, BusinessAccess, Role, User } from '@/types'

export const PAYMENT_METHODS = ['cash', 'bank', 'mpesa', 'tigo_pesa', 'airtel_money', 'halopesa', 'other'] as const
export type PaymentMethod = (typeof PAYMENT_METHODS)[number]

export const BILLING_CYCLES = ['monthly', 'annual'] as const
export type BillingCycle = (typeof BILLING_CYCLES)[number]

export const ADDON_TYPES = ['branch', 'user', 'sms'] as const
export type AddonType = (typeof ADDON_TYPES)[number]

export type EntryType = 'subscription' | 'addon' | 'extension'

export const BUSINESS_TYPES = ['retail', 'vehicle', 'stationery'] as const
export type BusinessType = (typeof BUSINESS_TYPES)[number]

export const BUSINESS_TYPE_LABEL: Record<BusinessType, string> = { retail: 'Retail', vehicle: 'Vehicle', stationery: 'Stationery' }

/**
 * The choices on the New Business form. "Wholesale & Retail" is a retail business created with
 * the wholesale_tier module on (wholesale price and quantity threshold on every product).
 */
export const BUSINESS_KINDS = [
  { key: 'retail', label: 'Retail', business_type: 'retail', wholesale: false },
  { key: 'wholesale_retail', label: 'Wholesale & Retail', business_type: 'retail', wholesale: true },
  { key: 'vehicle', label: 'Vehicle', business_type: 'vehicle', wholesale: false },
  { key: 'stationery', label: 'Stationery', business_type: 'stationery', wholesale: false },
] as const satisfies readonly { key: string; label: string; business_type: BusinessType; wholesale: boolean }[]

/** A business's type as shown to the Super Admin. */
export function businessTypeLabel(b: { business_type?: BusinessType; wholesale?: boolean }): string {
  const type = b.business_type ?? 'retail'
  return type === 'retail' && b.wholesale ? 'Wholesale & Retail' : BUSINESS_TYPE_LABEL[type]
}

export interface PlatformPlanRef {
  id: number
  code: string
  name: string
}

export interface PlatformBusiness {
  id: number
  name: string
  slug: string
  industry: string
  /** Fixed at creation; absent from an older backend (then retail). */
  business_type?: BusinessType
  /** Retail with the wholesale_tier module: shown as "Wholesale & Retail". */
  wholesale?: boolean
  /** The business logo, or null (Project 4). */
  logo_url?: string | null
  owner_name: string | null
  phone: string | null
  plan: PlatformPlanRef | null
  is_active: boolean
  users_count: number
  access: BusinessAccess
}

export interface PlatformBusinessUser {
  id: number
  name: string
  email: string | null
  phone: string | null
  role: Role
  is_active: boolean
  /**
   * A "Log in as" choice: an active user on the built-in Administrator role, or, when there is
   * none, any active admin. Absent from an older backend (then every active admin is offered).
   */
  can_impersonate?: boolean
}

export interface PlatformLocation {
  id: number
  name: string
  type: 'store' | 'shop'
  is_active: boolean
}

export interface PlatformEntry {
  id: number
  type: EntryType
  plan_id: number | null
  billing_cycle: BillingCycle | null
  addon_type: AddonType | null
  addon_quantity: number | null
  period_start: string | null
  period_end: string | null
  amount: string | number
  payment_method: PaymentMethod | null
  payment_reference: string | null
  paid_at: string | null
  note: string | null
  created_by: number | null
  created_at: string | null
  voided_at: string | null
  voided_by: number | null
  void_reason: string | null
}

export interface PlatformBusinessDetail extends PlatformBusiness {
  /** SRS decision 5: the one SMS pack sold as an add-on (absent from an older backend). */
  sms_pack?: { size: number; price: number }
  email: string | null
  address: string | null
  tin: string | null
  trial_ends_at: string | null
  users: PlatformBusinessUser[]
  locations: PlatformLocation[]
  entries: PlatformEntry[]
  modules: string[]
  /** Retail: shops/users/products. Vehicle: vehicles/users. */
  limits: Partial<Record<'shops' | 'users' | 'products' | 'vehicles', { max: number | null; used: number }>>
  /** This month's SMS usage (absent from an older backend). */
  sms?: SmsUsage
}

export interface PlatformPlan {
  id: number
  code: string
  name: string
  monthly_price: string | number
  annual_price: string | number
  max_shops: number
  max_users: number
  max_products: number | null
  sms_per_month: number
  features: string[]
  is_active: boolean
  business_type?: BusinessType
  /** Vehicle plans only; null for retail. */
  max_vehicles?: number | null
}

export const BUSINESS_MODULES = [
  { key: 'customers', label: 'Customers' },
  { key: 'saloon_center', label: 'Saloon Center' },
  { key: 'attendance', label: 'Attendance' },
  { key: 'distribution', label: 'Store→shop distribution' },
  { key: 'expiry_tracking', label: 'Expiry tracking' },
  { key: 'wholesale_tier', label: 'Wholesale price tier' },
  { key: 'measured_products', label: 'Products sold by measure' },
] as const

export const PLAN_FEATURES = [
  'bank_cash', 'purchase_forecast', 'branch_transfers', 'attendance',
  'consolidated_dashboard', 'branch_comparison', 'excel_pdf_reports', 'priority_support',
  'ai_reports', 'asked_products',
] as const

/** PUT /platform/plans/{id} — the code is immutable and not sent. */
export type UpdatePlanPayload = Omit<PlatformPlan, 'id' | 'code' | 'business_type' | 'max_products' | 'max_vehicles'> & {
  max_products?: number | null
  /** Vehicle plans only (required there, prohibited on retail). */
  max_vehicles?: number
}

export interface RevenueFilters {
  from?: string
  to?: string
  business_id?: number
  page?: number
}

export interface RevenuePayment {
  id: number
  business: { id: number; name: string }
  type: EntryType
  amount: number
  payment_method: PaymentMethod | null
  payment_reference: string | null
  paid_at: string
}

export interface Revenue {
  totals: { this_month: number; last_month: number; this_year: number }
  by_month: { month: string; amount: number }[]
  payments: RevenuePayment[]
  /** 100 payments per page. */
  payments_meta?: { current_page: number; last_page: number; per_page: number; total: number }
  expiring: { id: number; name: string; ends_at: string; days_left: number }[]
}

export interface BusinessFilters {
  type?: BusinessType
  status?: AccessStatus
  expiring_within?: number
}

export interface PaymentFields {
  billing_cycle: BillingCycle
  period_start?: string | null
  amount: number
  payment_method: PaymentMethod
  payment_reference?: string | null
  paid_at: string
}

/** POST /platform/businesses — the one-shot wizard (StoreBusinessRequest). */
export interface CreateBusinessPayload {
  business_type: BusinessType
  name: string
  industry: string
  contact_phone: string
  owner_name: string
  contact_email: string | null
  address: string | null
  tin: string | null
  plan_id: number
  start: 'trial' | 'payment'
  payment?: PaymentFields
  admin: { name: string; email: string; phone: string | null; password: string }
  /** Retail only; omit for a vehicle business. */
  store_name?: string
  shops?: string[]
  /** Retail only: create as "Wholesale & Retail" (wholesale_tier module on). */
  wholesale?: boolean
  /** Stationery only: one shop that buys straight into it (no store, no distribution). */
  single_shop?: boolean
}

export interface UpdateBusinessPayload {
  name?: string
  industry?: string
  contact_phone?: string
  owner_name?: string
  contact_email?: string | null
  address?: string | null
  tin?: string | null
}

/** POST /platform/businesses/{id}/entries (StoreSubscriptionEntryRequest). */
export type CreateEntryPayload =
  | {
      type: 'subscription'
      plan_id: number
      billing_cycle: BillingCycle
      period_start?: string | null
      period_end?: string | null
      amount: number
      payment_method: PaymentMethod | null
      payment_reference?: string | null
      paid_at: string | null
      note?: string | null
    }
  | {
      type: 'addon'
      addon_type: AddonType
      addon_quantity: number
      amount: number
      payment_method: PaymentMethod | null
      payment_reference?: string | null
      paid_at: string | null
      note?: string | null
    }
  | { type: 'extension'; days: number; note: string }

export interface EntryResult {
  entry: PlatformEntry
  access: BusinessAccess
}

export interface ImpersonationSession {
  token: string
  user: User
  business: { id: number; name: string }
  expires_at: string
}

export const platformApi = {
  businesses: (filters: BusinessFilters = {}) =>
    api.get<ApiResponse<PlatformBusiness[]>>('/platform/businesses', { params: filters }),
  business: (id: number) => api.get<ApiResponse<PlatformBusinessDetail>>(`/platform/businesses/${id}`),
  /** Same rules as the business's own logo upload (PNG/JPG/WebP/SVG, 1 MB); returns the business's brand block. */
  uploadBusinessLogo: (id: number, file: File) => {
    const form = new FormData()
    form.append('logo', file)
    return api.post<{ data: { name: string; display_name: string | null; logo_url: string | null } }>(`/platform/businesses/${id}/logo`, form, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  removeBusinessLogo: (id: number) =>
    api.delete<{ data: { name: string; display_name: string | null; logo_url: string | null } }>(`/platform/businesses/${id}/logo`),
  createBusiness: (payload: CreateBusinessPayload) =>
    api.post<ApiResponse<{ id: number }> & { warning?: string }>('/platform/businesses', payload),
  updateBusiness: (id: number, payload: UpdateBusinessPayload) =>
    api.put<ApiResponse<PlatformBusiness>>(`/platform/businesses/${id}`, payload),
  /** Changes the plan directly: an active plan of the business's own type. Dates and payments do not move. */
  setBusinessPlan: (id: number, planId: number) =>
    api.patch<ApiResponse<PlatformBusiness>>(`/platform/businesses/${id}/plan`, { plan_id: planId }),
  setBusinessActive: (id: number, isActive: boolean) =>
    api.patch<ApiResponse<PlatformBusiness>>(`/platform/businesses/${id}/active`, { is_active: isActive }),
  createLocation: (businessId: number, payload: { name: string; type: 'store' | 'shop' }) =>
    api.post<ApiResponse<PlatformLocation> & { warning?: string }>(`/platform/businesses/${businessId}/locations`, payload),
  updateLocation: (businessId: number, locationId: number, payload: { name?: string; is_active?: boolean }) =>
    api.patch<ApiResponse<PlatformLocation> & { warning?: string }>(`/platform/businesses/${businessId}/locations/${locationId}`, payload),
  setModules: (id: number, modules: string[]) =>
    api.patch<ApiResponse<{ id: number; modules: string[] }>>(`/platform/businesses/${id}/modules`, { modules }),
  createEntry: (businessId: number, payload: CreateEntryPayload) =>
    api.post<ApiResponse<EntryResult>>(`/platform/businesses/${businessId}/entries`, payload),
  voidEntry: (entryId: number, reason: string) =>
    api.post<ApiResponse<EntryResult>>(`/platform/entries/${entryId}/void`, { reason }),
  plans: () => api.get<ApiResponse<PlatformPlan[]>>('/platform/plans'),
  updatePlan: (id: number, payload: UpdatePlanPayload) =>
    api.put<ApiResponse<PlatformPlan>>(`/platform/plans/${id}`, payload),
  revenue: (filters: RevenueFilters = {}) =>
    api.get<ApiResponse<Revenue>>('/platform/revenue', { params: filters }),
  impersonate: (businessId: number, userId: number) =>
    api.post<ApiResponse<ImpersonationSession>>(`/platform/businesses/${businessId}/impersonate`, { user_id: userId }),
}
