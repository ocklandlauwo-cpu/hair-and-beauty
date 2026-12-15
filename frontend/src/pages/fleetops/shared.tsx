import { useQuery } from '@tanstack/react-query'
import { fleetApi, type VehicleRow } from '@/api/fleet'
import type { PaginatedResponse } from '@/types'

/** Shared bits of the V5 pages (expenses, incidents, reminders). */

async function allPages<T>(fetchPage: (page: number) => Promise<PaginatedResponse<T>>): Promise<T[]> {
  const first = await fetchPage(1)
  const rest = await Promise.all(Array.from({ length: Math.max(0, first.meta.last_page - 1) }, (_, i) => fetchPage(i + 2)))
  return [first, ...rest].flatMap(p => p.data)
}

/** Every vehicle of the business (any status), for pickers and filters. */
export function useAllVehicles() {
  return useQuery({
    queryKey: ['vehicles', 'pick-all'],
    queryFn: () => allPages(page => fleetApi.listVehicles({ page }).then(r => r.data)),
    staleTime: 60_000,
  })
}

export function VehicleOptions({ vehicles }: { vehicles: VehicleRow[] | undefined }) {
  return <>{(vehicles ?? []).map(v => <option key={v.id} value={v.id}>{v.plate_number}</option>)}</>
}

/** The vehicle id from ?vehicle_id= (links from the vehicle page), or ''. */
export function vehicleParam(search: URLSearchParams): string {
  const v = search.get('vehicle_id')
  return v && /^\d+$/.test(v) ? v : ''
}
