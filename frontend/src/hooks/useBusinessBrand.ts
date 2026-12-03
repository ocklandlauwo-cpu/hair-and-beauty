import { useQuery } from '@tanstack/react-query'
import { authApi } from '@/api/auth'
import { useAuth } from '@/contexts/AuthContext'
import type { User } from '@/types'

export interface Brand {
  /** The legal name. */
  name: string
  /** The shown name (display name, else the legal name). */
  displayName: string
  logoUrl: string | null
  defaultWholesaleThreshold: number
}

/** The backend default when the business has not set one. */
export const DEFAULT_WHOLESALE_THRESHOLD = 12

/**
 * The signed-in business's name, logo and default threshold. Reads the shared ['me'] query
 * (observe only, like useEntitlements) so a settings save shows at once; falls back to the
 * user saved at login.
 */
export function useBusinessBrand(): Brand | null {
  const { user } = useAuth()
  const { data: me } = useQuery<User>({
    queryKey: ['me'],
    queryFn: () => authApi.me().then((r) => r.data.data),
    staleTime: 5 * 60_000,
    enabled: false,
  })
  const business = (me && user && me.id === user.id ? me.business : null) ?? user?.business
  if (!business) return null
  return {
    name: business.name,
    displayName: business.display_name || business.name,
    logoUrl: business.logo_url ?? null,
    defaultWholesaleThreshold: business.default_wholesale_threshold ?? DEFAULT_WHOLESALE_THRESHOLD,
  }
}
