import { Navigate } from 'react-router-dom'
import { useEntitlements } from '@/hooks/useEntitlements'
import { usePermissions } from '@/hooks/usePermissions'
import DashboardPage from '@/pages/DashboardPage'
import VehicleDashboardPage from '@/pages/fleetops/VehicleDashboardPage'

/** The first screen of a vehicle business the user may open; Fleet when they can see it. */
const VEHICLE_HOMES = [
  { perm: 'fleet.view', to: '/fleet' },
  { perm: 'users.manage', to: '/users' },
  { perm: 'roles.manage', to: '/roles' },
  { perm: 'settings.manage', to: '/settings' },
] as const

/** The index screen: the retail dashboard, the vehicle dashboard, or else the first vehicle screen allowed. */
export default function HomeRoute() {
  const { businessType } = useEntitlements()
  const { can } = usePermissions()
  if (businessType !== 'vehicle') return <DashboardPage />
  // V6: the vehicle dashboard for anyone who may see the fleet or the rent.
  if (can('fleet.view') || can('rent.view')) return <VehicleDashboardPage />
  // Never send a user to a screen that would send them straight back here.
  const home = VEHICLE_HOMES.find((h) => can(h.perm))
  if (!home) return <p className="text-sm text-gray-500">Your role has no screens yet. Ask an administrator to update it.</p>
  return <Navigate to={home.to} replace />
}
