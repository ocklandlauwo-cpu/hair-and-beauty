import type { BusinessEntitlements, BusinessType, Role } from '@/types'

/** Professional with every module (Hair & Beauty today), with overrides. */
export function makeEntitlements(overrides: Partial<BusinessEntitlements> = {}): BusinessEntitlements {
  return {
    plan: { code: 'professional', name: 'Professional' },
    features: [
      'bank_cash', 'purchase_forecast', 'branch_transfers', 'attendance', 'consolidated_dashboard',
      'branch_comparison', 'excel_pdf_reports', 'priority_support', 'ai_reports', 'asked_products',
    ],
    modules: ['customers', 'saloon_center', 'attendance', 'distribution', 'expiry_tracking', 'wholesale_tier'],
    limits: {
      shops: { max: 5, used: 2 },
      users: { max: 20, used: 7 },
      products: { max: null, used: 1240 },
    },
    direct_purchase_roles: ['admin', 'store_keeper'],
    locked: {},
    ...overrides,
  }
}

/** Starter: no paid features, no optional modules. */
export function starterEntitlements(overrides: Partial<BusinessEntitlements> = {}): BusinessEntitlements {
  return makeEntitlements({
    plan: { code: 'starter', name: 'Starter' },
    features: [],
    modules: [],
    limits: {
      shops: { max: 1, used: 1 },
      users: { max: 3, used: 3 },
      products: { max: 2000, used: 1240 },
    },
    locked: {
      bank_cash: 'Business', purchase_forecast: 'Business', branch_transfers: 'Business', attendance: 'Business',
      consolidated_dashboard: 'Professional', branch_comparison: 'Professional', excel_pdf_reports: 'Business',
      priority_support: 'Professional', ai_reports: 'Professional', asked_products: 'Professional',
    },
    ...overrides,
  })
}

/** Signs a business user in through localStorage (read by AuthProvider on mount). */
export function signIn(role: Role, entitlements?: BusinessEntitlements, extra: { location_id?: number | null; permissions?: string[]; business_type?: BusinessType } = {}): void {
  localStorage.setItem('auth_token', 't')
  localStorage.setItem('auth_user', JSON.stringify({
    id: 1, name: 'Test User', email: 't@example.com', role, location_id: extra.location_id ?? null, is_active: true,
    ...(extra.permissions ? { permissions: extra.permissions } : {}),
    business: { id: 1, name: 'Biz', entitlements, ...(extra.business_type ? { business_type: extra.business_type } : {}) },
    created_at: '', updated_at: '',
  }))
}

export const VEHICLE_PERMISSIONS = [
  'fleet.view', 'fleet.manage', 'drivers.manage', 'assignments.manage', 'fleet.expenses', 'fleet.incidents', 'users.manage', 'roles.manage', 'settings.manage',
  'rent.view', 'rent.manage', 'payments.record', 'payments.approve', 'payments.void', 'suspensions.approve', 'rent.reconcile', 'contracts.approve',
]

/** A vehicle business's entitlements: no modules, vehicle and user limits. */
export function vehicleEntitlements(overrides: Partial<BusinessEntitlements> = {}): BusinessEntitlements {
  return makeEntitlements({
    plan: { code: 'veh_starter', name: 'Starter' },
    features: [],
    modules: [],
    limits: { vehicles: { max: 5, used: 2 }, users: { max: 3, used: 1 } },
    ...overrides,
  })
}

/** Signs in a vehicle business's administrator (base role admin, Fleet permissions). */
export function signInVehicle(permissions: string[] = VEHICLE_PERMISSIONS, entitlements = vehicleEntitlements()): void {
  signIn('admin', entitlements, { permissions, business_type: 'vehicle' })
}
