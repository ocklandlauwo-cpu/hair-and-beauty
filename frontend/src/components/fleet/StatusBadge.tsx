import Badge from '@/components/ui/Badge'
import type { VehicleStatus } from '@/api/fleet'

export const VEHICLE_STATUS: Record<VehicleStatus, { label: string; variant: 'success' | 'info' | 'warning' | 'danger' | 'default' }> = {
  available: { label: 'Available', variant: 'success' },
  assigned: { label: 'Assigned', variant: 'info' },
  maintenance: { label: 'Maintenance', variant: 'warning' },
  accident: { label: 'Accident', variant: 'danger' },
  stolen: { label: 'Stolen', variant: 'danger' },
  disposed: { label: 'Disposed', variant: 'default' },
  transferred: { label: 'Transferred', variant: 'info' },
}

export const VEHICLE_STATUSES = Object.keys(VEHICLE_STATUS) as VehicleStatus[]

export default function StatusBadge({ status }: { status: VehicleStatus }) {
  const s = VEHICLE_STATUS[status]
  return <Badge variant={s.variant}>{s.label}</Badge>
}
