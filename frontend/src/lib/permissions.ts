import type { User } from '@/types'

/** Every permission key of the backend catalogue (App\Support\Permissions::ALL), in catalogue order. */
export const PERMISSION_KEYS = [
  'sales.record', 'sales.discount', 'sales.price_override', 'sales.revert', 'sales.view_all',
  'purchases.view', 'purchases.record', 'purchases.correct', 'suppliers.manage',
  'stock.view', 'stock.adjust', 'distributions.create', 'distributions.confirm', 'distributions.revert',
  'products.manage', 'products.set_prices', 'batches.manage', 'categories.manage', 'providers.manage',
  'clients.create', 'clients.manage',
  'expenses.record', 'expenses.view_all', 'reconciliations.submit', 'reconciliations.verify', 'bank.manage',
  'reports.pnl', 'reports.sales', 'reports.download', 'reports.insights', 'dashboard.business',
  'users.manage', 'roles.manage', 'attendance.clock', 'attendance.view_all',
  'settings.manage', 'news.manage', 'saloon.record', 'saloon.manage', 'services.manage', 'equipment.manage', 'counters.record', 'counters.review', 'wastage.record', 'wastage.approve', 'orders.manage', 'orders.cancel',
  'sms.send',
  'fleet.view', 'fleet.manage', 'drivers.manage', 'assignments.manage', 'fleet.expenses', 'fleet.incidents',
  'rent.view', 'rent.manage', 'payments.record', 'payments.approve', 'payments.void', 'suspensions.approve', 'rent.reconcile', 'contracts.approve',
] as const

export type PermissionKey = (typeof PERMISSION_KEYS)[number]

/**
 * The built-in roles' defaults (backend Permissions::DEFAULTS). Only used for a session saved
 * before /auth/me returned `permissions`, until it refreshes, so the app behaves as it did then.
 * The server decides every action either way.
 */
const LEGACY_DEFAULTS: Record<'store_keeper' | 'seller', readonly PermissionKey[]> = {
  store_keeper: [
    'sales.view_all', 'purchases.view', 'purchases.record', 'stock.view', 'distributions.create',
    'distributions.revert', 'batches.manage', 'expenses.record', 'expenses.view_all', 'reports.pnl',
    'reports.download', 'attendance.clock', 'attendance.view_all',
  ],
  seller: [
    'sales.record', 'sales.discount', 'sales.price_override', 'stock.view', 'distributions.confirm',
    'clients.create', 'expenses.record', 'reconciliations.submit', 'reports.pnl', 'attendance.clock',
    'saloon.record',
  ],
}

/** The permission keys of a user: the server list, or the base role's defaults for an old session. */
export function permissionsOf(user: Pick<User, 'role' | 'permissions'> | null | undefined): readonly string[] {
  if (!user) return []
  if (Array.isArray(user.permissions)) return user.permissions
  if (user.role === 'admin' || user.role === 'super_admin') return PERMISSION_KEYS
  return LEGACY_DEFAULTS[user.role] ?? []
}
