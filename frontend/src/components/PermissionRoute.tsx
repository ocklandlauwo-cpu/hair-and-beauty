import { Navigate, Outlet } from 'react-router-dom'
import { useAuth } from '@/contexts/AuthContext'
import { usePermissions } from '@/hooks/usePermissions'
import type { PermissionKey } from '@/lib/permissions'
import type { Role } from '@/types'

interface PermissionRouteProps {
  /** The user needs at least one of these keys. */
  perm: PermissionKey | PermissionKey[]
  /** Optional base-role scope, for screens built for one base's data (e.g. a shop or the whole business). */
  allow?: Role[]
  redirectTo?: string
}

/** Route guard on a permission key (and optionally a base role). The server still checks every request. */
export default function PermissionRoute({ perm, allow, redirectTo = '/' }: PermissionRouteProps) {
  const { user } = useAuth()
  const { can } = usePermissions()
  const keys = Array.isArray(perm) ? perm : [perm]
  if (!user || (allow && !allow.includes(user.role)) || !keys.some(can)) {
    return <Navigate to={redirectTo} replace />
  }
  return <Outlet />
}
