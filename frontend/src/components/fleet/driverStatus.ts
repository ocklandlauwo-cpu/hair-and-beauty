import type { DriverStatus } from '@/api/fleet'

export const DRIVER_STATUS: Record<DriverStatus, { label: string; variant: 'success' | 'warning' | 'danger' }> = {
  active: { label: 'Active', variant: 'success' },
  inactive: { label: 'Inactive', variant: 'warning' },
  blacklisted: { label: 'Blacklisted', variant: 'danger' },
}

export const DRIVER_STATUSES = Object.keys(DRIVER_STATUS) as DriverStatus[]
