import { useQuery } from '@tanstack/react-query'
import { authApi } from '@/api/auth'
import { useAuth } from '@/contexts/AuthContext'
import type {
  BusinessEntitlements, BusinessModule, BusinessType, DirectPurchaseRole, LimitName, LimitUsage, PlanFeature,
} from '@/types'

/** The backend default when the business has not set direct_purchase_roles. */
export const DEFAULT_DIRECT_PURCHASE_ROLES: DirectPurchaseRole[] = ['admin', 'store_keeper']

/** The lock text for a feature the plan does not include (nav tooltip and upgrade page). */
export function lockedText(requiredPlan: string | null | undefined): string {
  return `Available on ${requiredPlan ?? 'a higher'} plan — contact Biashara Kidigit`
}

/** The message shown when a limit is full (same wording as the server's plan_limit_reached). */
export function limitFullText(name: LimitName, max: number): string {
  return `Your plan allows ${max} ${name}. Contact Biashara Kidigit to add more.`
}

export interface EntitlementsAccess {
  /** The business's type; retail when unknown (an older saved session). */
  businessType: BusinessType
  entitlements: BusinessEntitlements | null
  hasFeature: (feature: PlanFeature) => boolean
  hasModule: (module: BusinessModule) => boolean
  /** The lock text for a locked feature, or null when the feature is available. */
  lockFor: (feature: PlanFeature) => string | null
  limit: (name: LimitName) => LimitUsage | null
  /** True when the limit is reached (never for unlimited or unknown). */
  isFull: (name: LimitName) => boolean
  directPurchaseRoles: DirectPurchaseRole[]
}

/**
 * Helpers over the entitlements payload. Without a payload (a session stored before
 * entitlements existed, until /auth/me refreshes it) nothing is hidden or locked: the
 * server still refuses anything the plan does not allow.
 */
export function accessFor(
  entitlements: BusinessEntitlements | null | undefined,
  businessType: BusinessType = 'retail',
): EntitlementsAccess {
  const e = entitlements ?? null
  const hasFeature = (f: PlanFeature) => e === null || e.features.includes(f)
  const limit = (name: LimitName) => e?.limits?.[name] ?? null
  return {
    businessType,
    entitlements: e,
    hasFeature,
    hasModule: (m) => e === null || e.modules.includes(m),
    lockFor: (f) => (hasFeature(f) ? null : lockedText(e?.locked?.[f])),
    limit,
    isFull: (name) => {
      const l = limit(name)
      return l !== null && l.max !== null && l.used >= l.max
    },
    directPurchaseRoles: e?.direct_purchase_roles ?? DEFAULT_DIRECT_PURCHASE_ROLES,
  }
}

/**
 * The signed-in business's entitlements. Reads the shared ['me'] query (fetched by
 * SubscriptionBanner, always mounted in AppLayout) so changes show up when it refreshes;
 * falls back to the user saved at login.
 */
export function useEntitlements(): EntitlementsAccess {
  const { user } = useAuth()
  const { data: me } = useQuery({
    queryKey: ['me'],
    queryFn: () => authApi.me().then((r) => r.data.data),
    staleTime: 5 * 60_000,
    // Observe only: the banner owns the fetch, so pages and tests do not each call /auth/me.
    enabled: false,
  })
  return accessFor(
    me?.business?.entitlements ?? user?.business?.entitlements,
    me?.business?.business_type ?? user?.business?.business_type ?? 'retail',
  )
}
