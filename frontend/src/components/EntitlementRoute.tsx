import { Outlet } from 'react-router-dom'
import { useEntitlements } from '@/hooks/useEntitlements'
import UpgradePage from '@/pages/UpgradePage'
import type { BusinessModule, PlanFeature } from '@/types'

export const MODULE_DISABLED_TEXT = 'This module is not enabled for your business.'

interface EntitlementRouteProps {
  feature?: PlanFeature
  modules?: BusinessModule[]
}

/**
 * Route guard for plan features and business modules: a module that is off or a locked
 * feature renders the upgrade page instead of the screen (the API refuses it as well).
 */
export default function EntitlementRoute({ feature, modules = [] }: EntitlementRouteProps) {
  const access = useEntitlements()
  if (modules.some(m => !access.hasModule(m))) {
    return <UpgradePage title="Not enabled" message={MODULE_DISABLED_TEXT} />
  }
  const lock = feature ? access.lockFor(feature) : null
  if (lock) return <UpgradePage message={lock} />
  return <Outlet />
}
