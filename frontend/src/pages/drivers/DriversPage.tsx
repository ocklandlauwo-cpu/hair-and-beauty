import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Plus, Search } from 'lucide-react'
import { fleetApi, type DriverRow, type DriverStatus } from '@/api/fleet'
import DataTable from '@/components/ui/DataTable'
import Badge from '@/components/ui/Badge'
import { DRIVER_STATUS, DRIVER_STATUSES } from '@/components/fleet/driverStatus'
import { usePermissions } from '@/hooks/usePermissions'
import { inputClass } from '@/components/platform/platformUi'

export default function DriversPage() {
  const { can } = usePermissions()
  const canManage = can('drivers.manage')
  const [search, setSearch] = useState('')
  const [debounced, setDebounced] = useState('')
  const [status, setStatus] = useState<DriverStatus | ''>('')
  const [page, setPage] = useState(1)

  useEffect(() => {
    const t = setTimeout(() => setDebounced(search), 250)
    return () => clearTimeout(t)
  }, [search])

  const params = { ...(debounced ? { search: debounced } : {}), ...(status ? { status } : {}), page }
  const { data, isLoading } = useQuery({
    queryKey: ['drivers', params],
    queryFn: () => fleetApi.listDrivers(params).then(r => r.data),
  })

  const columns = [
    { key: 'name', header: 'Name', render: (d: DriverRow) => <Link to={`/drivers/${d.id}`} className="font-medium text-primary-700 hover:underline">{d.full_name}</Link> },
    { key: 'phone', header: 'Phone', render: (d: DriverRow) => d.phone ?? '—' },
    { key: 'status', header: 'Status', render: (d: DriverRow) => <Badge variant={DRIVER_STATUS[d.status].variant}>{DRIVER_STATUS[d.status].label}</Badge> },
    {
      key: 'vehicle', header: 'Vehicle',
      render: (d: DriverRow) => d.current_vehicle
        ? <Link to={`/fleet/${d.current_vehicle.id}`} className="text-primary-700 hover:underline">{d.current_vehicle.plate_number}</Link>
        : '—',
    },
  ]

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold text-gray-900">Drivers</h1>
        {canManage && (
          <Link to="/drivers/new" className="flex items-center gap-2 rounded-xl bg-primary-600 px-4 h-10 text-sm font-semibold text-white hover:bg-primary-700">
            <Plus size={16} /> Add driver
          </Link>
        )}
      </div>

      <div className="flex flex-wrap items-end gap-3">
        <div className="relative">
          <Search size={14} className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
          <input
            type="search"
            aria-label="Search drivers"
            placeholder="Search name or phone…"
            value={search}
            onChange={e => { setSearch(e.target.value); setPage(1) }}
            className="h-10 rounded-lg border border-warm-200 pl-9 pr-3 text-sm"
          />
        </div>
        <label className="text-xs text-gray-600">
          <span className="mr-1">Status</span>
          <select aria-label="Status" value={status} onChange={e => { setStatus(e.target.value as DriverStatus | ''); setPage(1) }} className={`${inputClass} !w-auto`}>
            <option value="">All</option>
            {DRIVER_STATUSES.map(s => <option key={s} value={s}>{DRIVER_STATUS[s].label}</option>)}
          </select>
        </label>
      </div>

      <DataTable columns={columns} data={data?.data ?? []} isLoading={isLoading} emptyMessage="No drivers found." />

      {data && data.meta.last_page > 1 && (
        <div className="flex items-center justify-between text-sm text-gray-500">
          <span>Page {data.meta.current_page} of {data.meta.last_page} ({data.meta.total} total)</span>
          <div className="flex gap-2">
            <button disabled={page === 1} onClick={() => setPage(p => p - 1)} className="rounded border border-gray-200 px-3 h-8 disabled:opacity-40 hover:bg-gray-50">Previous</button>
            <button disabled={page === data.meta.last_page} onClick={() => setPage(p => p + 1)} className="rounded border border-gray-200 px-3 h-8 disabled:opacity-40 hover:bg-gray-50">Next</button>
          </div>
        </div>
      )}
    </div>
  )
}
