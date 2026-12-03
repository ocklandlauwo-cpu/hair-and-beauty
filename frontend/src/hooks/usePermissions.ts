import { useCallback } from 'react'
import { useQuery } from '@tanstack/react-query'
import { authApi } from '@/api/auth'
import { useAuth } from '@/contexts/AuthContext'
import { permissionsOf, type PermissionKey } from '@/lib/permissions'
import type { User } from '@/types'

/**
 * The signed-in user's permissions. Like useEntitlements it observes the shared ['me'] query
 * (fetched by SubscriptionBanner) so a role change shows up when it refreshes, and falls back
 * to the user saved at login. `can(key)` only hides or shows UI: the server checks every action.
 */
export function usePermissions(): { can: (key: PermissionKey) => boolean; permissions: readonly string[] } {
  const { user } = useAuth()
  const { data: me } = useQuery<User>({
    queryKey: ['me'],
    queryFn: () => authApi.me().then((r) => r.data.data),
    staleTime: 5 * 60_000,
    enabled: false,
  })
  // The fresh /me only counts for the same user (the cache is cleared on every login anyway).
  const source = me && user && me.id === user.id && Array.isArray(me.permissions) ? me : user
  const permissions = permissionsOf(source)
  const can = useCallback((key: PermissionKey) => permissions.includes(key), [permissions])
  return { can, permissions }
}

/** Shorthand for components that only need `can`. */
export function useCan(): (key: PermissionKey) => boolean {
  return usePermissions().can
}
