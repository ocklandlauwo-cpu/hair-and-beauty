import { Navigate, Outlet } from 'react-router-dom'
import { useAuth } from '@/contexts/AuthContext'
import type { Role } from '@/types'

interface RoleRouteProps {
  allow: Role[]
  redirectTo?: string
}

export default function RoleRoute({ allow, redirectTo = '/' }: RoleRouteProps) {
  const { user } = useAuth()
  if (!user || !allow.includes(user.role)) {
    return <Navigate to={redirectTo} replace />
  }
  return <Outlet />
}
