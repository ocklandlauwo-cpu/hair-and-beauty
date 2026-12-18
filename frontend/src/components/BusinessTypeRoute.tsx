import { Navigate, Outlet } from 'react-router-dom'
import { useEntitlements } from '@/hooks/useEntitlements'
import type { BusinessType } from '@/types'

/**
 * Route guard on the business type. A screen of the other type sends the user to "/",
 * whose index shows the right home (dashboard for retail, Fleet for vehicle). The server
 * refuses the other type's endpoints either way.
 */
export default function BusinessTypeRoute({ type, types }: { type?: BusinessType; types?: readonly BusinessType[] }) {
  const { businessType } = useEntitlements()
  const allowed = types ?? (type ? [type] : [])
  return allowed.includes(businessType) ? <Outlet /> : <Navigate to="/" replace />
}
