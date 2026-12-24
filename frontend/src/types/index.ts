export type Role = 'admin' | 'store_keeper' | 'seller' | 'super_admin'

/** The base roles a business role is built on. */
export type BaseRole = 'admin' | 'store_keeper' | 'seller'

export type AccessStatus = 'inactive' | 'trial' | 'active' | 'grace' | 'read_only'

export interface BusinessAccess {
  status: AccessStatus
  ends_at: string | null
  grace_ends_at: string | null
  days_left: number | null
}

export type PlanFeature =
  | 'bank_cash' | 'purchase_forecast' | 'branch_transfers' | 'attendance'
  | 'consolidated_dashboard' | 'branch_comparison' | 'excel_pdf_reports' | 'priority_support'
  | 'ai_reports' | 'asked_products'

export type BusinessModule =
  | 'customers' | 'saloon_center' | 'attendance' | 'distribution' | 'expiry_tracking' | 'wholesale_tier' | 'measured_products'

export type BusinessType = 'retail' | 'vehicle' | 'stationery'

export type LimitName = 'shops' | 'users' | 'products' | 'vehicles'

export interface LimitUsage {
  /** null = unlimited */
  max: number | null
  used: number
}

export type DirectPurchaseRole = 'admin' | 'store_keeper' | 'seller'

/** What the business's plan, add-ons, modules and settings allow (backend Entitlements::toArray). */
export interface BusinessEntitlements {
  plan: { code: string; name: string } | null
  features: PlanFeature[]
  modules: BusinessModule[]
  /** Retail: shops, users, products. Vehicle: vehicles, users. */
  limits: Partial<Record<LimitName, LimitUsage>>
  direct_purchase_roles: DirectPurchaseRole[]
  /** Locked feature → the name of the cheapest plan that has it (null when none does). */
  locked: Partial<Record<PlanFeature, string | null>>
  /** Until the first payment (trial, grace, extensions) on a bigger plan: the smallest plan whose limits apply. */
  trial_capped_to?: string | null
}

export interface User {
  id: number
  name: string
  email: string
  phone?: string | null
  /** The base role (data scope). The business's own role is `custom_role`. */
  role: Role
  /** The role the user is assigned (users list and /auth/me). */
  role_id?: number | null
  custom_role?: { id: number; name: string; base_role: BaseRole } | null
  /** Effective permission keys from /auth/me; absent on a session saved before Project 4. */
  permissions?: string[]
  location_id: number | null
  is_active: boolean
  business?: {
    id: number
    name: string
    /** The resolved shown name (falls back to name). */
    display_name?: string
    /** Set at creation, never changes; a session saved before it existed counts as retail. */
    business_type?: BusinessType
    logo_url?: string | null
    default_wholesale_threshold?: number
    sms_summary?: { frequency: 'off' | 'daily' | 'weekly' | 'monthly'; recipients: number[] }
    /** Vehicle V3: drivers are texted when a rent payment is approved (true when never set). */
    rent_payment_sms?: boolean
    /** Stationery: SMS the customer when an order is completed (missing = on). */
    order_ready_sms?: boolean
    /** Stationery: automatic debt reminder SMS (missing = on). */
    debt_reminder_sms?: boolean
    /** Vehicle businesses: the terms the business wrote for its contract PDFs. */
    contract_terms?: { sw: string | null; en: string | null } | null
    access?: BusinessAccess
    entitlements?: BusinessEntitlements
  } | null
  impersonation?: { expires_at: string } | null
  created_at: string
  updated_at: string
}

export interface ApiResponse<T> {
  data: T
  message?: string
}

export interface PaginatedResponse<T> {
  data: T[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
  }
}

export interface ApiError {
  message: string
  errors?: Record<string, string[]>
}
