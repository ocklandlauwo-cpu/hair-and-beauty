import api from '@/lib/axios'
import type { BusinessAccess, BusinessEntitlements, DirectPurchaseRole } from '@/types'

export interface SubscriptionPlan {
  code: string
  name: string
  business_type?: 'retail' | 'vehicle'
  max_shops: number
  /** Vehicle plans only (null on retail plans). */
  max_vehicles?: number | null
  max_users: number
  max_products: number | null
  sms_per_month: number
}

export interface SubscriptionHistoryEntry {
  type: 'subscription' | 'addon' | 'extension'
  plan_name: string | null
  billing_cycle: 'monthly' | 'annual' | null
  addon_type: 'branch' | 'user' | 'sms' | null
  addon_quantity: number | null
  period_start: string | null
  period_end: string | null
  amount: string | number
  paid_at: string | null
  note: string | null
}

export interface BusinessSubscription {
  plan: SubscriptionPlan | null
  access: BusinessAccess
  entries: SubscriptionHistoryEntry[]
}

/** The business block of the settings and logo responses (display_name is the raw setting, null when unset). */
export interface BusinessBrand {
  name: string
  display_name: string | null
  logo_url: string | null
  default_wholesale_threshold: number
}

export interface BusinessSettingsUpdate {
  display_name?: string | null
  default_wholesale_threshold?: number
  direct_purchase_roles?: DirectPurchaseRole[]
  sms_summary_frequency?: SmsSummaryFrequency
  /** Active built-in Administrators with a phone; needed (1+) unless the frequency is off. */
  sms_summary_recipients?: number[]
  /** Vehicle businesses only: text the driver when a rent payment is approved. */
  rent_payment_sms?: boolean
  /** Stationery businesses only: the order-ready SMS and the automatic debt reminders. */
  order_ready_sms?: boolean
  debt_reminder_sms?: boolean
  /** Vehicle businesses only: the terms printed on contract PDFs (up to 10,000 characters each). */
  contract_terms_sw?: string | null
  contract_terms_en?: string | null
}

export type SmsSummaryFrequency = 'off' | 'daily' | 'weekly' | 'monthly'

export const businessApi = {
  // This endpoint returns the payload unwrapped (no `data` envelope).
  subscription: () => api.get<BusinessSubscription>('/business/subscription'),
  /** settings.manage; only the keys sent change. Admin must stay in direct_purchase_roles. */
  updateSettings: (data: BusinessSettingsUpdate) =>
    api.put<{ data: { settings: Record<string, unknown>; business?: BusinessBrand; entitlements: BusinessEntitlements } }>('/business/settings', data),
  /** PNG, JPG, WebP or SVG, at most 1 MB (settings.manage). */
  uploadLogo: (file: File) => {
    const form = new FormData()
    form.append('logo', file)
    // multipart: the instance default (JSON) would serialise the FormData.
    return api.post<{ data: BusinessBrand }>('/business/logo', form, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  removeLogo: () => api.delete<{ data: BusinessBrand }>('/business/logo'),
}

/** The logo upload limits the server applies (BusinessLogo rules). */
export const LOGO_MAX_BYTES = 1024 * 1024
export const LOGO_ACCEPT = 'image/png,image/jpeg,image/webp,image/svg+xml,.png,.jpg,.jpeg,.webp,.svg'
