import api from '@/lib/axios'
import type { AccessStatus, ApiResponse, BusinessAccess, Role, User } from '@/types'

export const PAYMENT_METHODS = ['cash', 'bank', 'mpesa', 'tigo_pesa', 'airtel_money', 'halopesa', 'other'] as const
export type PaymentMethod = (typeof PAYMENT_METHODS)[number]

export const BILLING_CYCLES = ['monthly', 'annual'] as const
export type BillingCycle = (typeof BILLING_CYCLES)[number]

export const ADDON_TYPES = ['branch', 'user', 'sms'] as const
export type AddonType = (typeof ADDON_TYPES)[number]

export type EntryType = 'subscription' | 'addon' | 'extension'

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
  email: string | null
  address: string | null
  tin: string | null
  trial_ends_at: string | null
  users: PlatformBusinessUser[]
  locations: PlatformLocation[]
  entries: PlatformEntry[]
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
}

export interface BusinessFilters {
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
  store_name: string
  shops: string[]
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
  createBusiness: (payload: CreateBusinessPayload) =>
    api.post<ApiResponse<{ id: number }>>('/platform/businesses', payload),
  updateBusiness: (id: number, payload: UpdateBusinessPayload) =>
    api.put<ApiResponse<PlatformBusiness>>(`/platform/businesses/${id}`, payload),
  setBusinessActive: (id: number, isActive: boolean) =>
    api.patch<ApiResponse<PlatformBusiness>>(`/platform/businesses/${id}/active`, { is_active: isActive }),
  createLocation: (businessId: number, payload: { name: string; type: 'store' | 'shop' }) =>
    api.post<ApiResponse<PlatformLocation>>(`/platform/businesses/${businessId}/locations`, payload),
  updateLocation: (businessId: number, locationId: number, payload: { name?: string; is_active?: boolean }) =>
    api.patch<ApiResponse<PlatformLocation>>(`/platform/businesses/${businessId}/locations/${locationId}`, payload),
  createEntry: (businessId: number, payload: CreateEntryPayload) =>
    api.post<ApiResponse<EntryResult>>(`/platform/businesses/${businessId}/entries`, payload),
  voidEntry: (entryId: number, reason: string) =>
    api.post<ApiResponse<EntryResult>>(`/platform/entries/${entryId}/void`, { reason }),
  plans: () => api.get<ApiResponse<PlatformPlan[]>>('/platform/plans'),
  impersonate: (businessId: number, userId: number) =>
    api.post<ApiResponse<ImpersonationSession>>(`/platform/businesses/${businessId}/impersonate`, { user_id: userId }),
}
