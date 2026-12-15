import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Plus, Search } from 'lucide-react'
import { fleetApi, type VehicleRow, type VehicleStatus } from '@/api/fleet'
import DataTable from '@/components/ui/DataTable'
import UsageBadge from '@/components/UsageBadge'
import StatusBadge, { VEHICLE_STATUS, VEHICLE_STATUSES } from '@/components/fleet/StatusBadge'
import { limitFullText, useEntitlements } from '@/hooks/useEntitlements'
import { fmtMoney } from '@/api/rent'
import { usePermissions } from '@/hooks/usePermissions'
import { inputClass, secondaryButton } from '@/components/platform/platformUi'
import VehicleTypesDialog from './VehicleTypesDialog'

export default function FleetPage() {
  const { can } = usePermissions()
  const canManage = can('fleet.manage')
  const access = useEntitlements()
  const full = access.isFull('vehicles')
  const max = access.limit('vehicles')?.max ?? null

  const [search, setSearch] = useState('')
  const [debounced, setDebounced] = useState('')
  const [typeId, setTypeId] = useState('')
  const [status, setStatus] = useState<VehicleStatus | ''>('')
  const [page, setPage] = useState(1)
  const [typesOpen, setTypesOpen] = useState(false)

  useEffect(() => {
    const t = setTimeout(() => setDebounced(search), 250)
    return () => clearTimeout(t)
  }, [search])

  const params = {
    ...(debounced ? { search: debounced } : {}),
    ...(typeId ? { type_id: Number(typeId) } : {}),
    ...(status ? { status } : {}),
    page,
  }

  const { data, isLoading } = useQuery({
    queryKey: ['vehicles', params],
    queryFn: () => fleetApi.listVehicles(params).then(r => r.data),
  })
  const { data: summary } = useQuery({
    queryKey: ['vehicle-summary'],
    queryFn: () => fleetApi.vehicleSummary().then(r => r.data.data),
  })
  const { data: types } = useQuery({
    queryKey: ['vehicle-types'],
    queryFn: () => fleetApi.listVehicleTypes().then(r => r.data.data),
  })

  const columns = [
    { key: 'plate', header: 'Plate', render: (v: VehicleRow) => <Link to={`/fleet/${v.id}`} className="font-medium text-primary-700 hover:underline">{v.plate_number}</Link> },
    { key: 'type', header: 'Type', render: (v: VehicleRow) => v.type?.name ?? '—' },
    { key: 'make', header: 'Make / Model', render: (v: VehicleRow) => [v.make, v.model].filter(Boolean).join(' ') || '—' },
    { key: 'status', header: 'Status', render: (v: VehicleRow) => <StatusBadge status={v.status} /> },
    {
      key: 'driver', header: 'Driver',
      render: (v: VehicleRow) => v.current_driver
        ? <Link to={`/drivers/${v.current_driver.id}`} className="text-primary-700 hover:underline">{v.current_driver.full_name}</Link>
        : '—',
    },
  ]

  const addClass = 'flex items-center gap-2 rounded-xl bg-primary-600 px-4 h-10 text-sm font-semibold text-white'

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold text-gray-900">Fleet</h1>
        <div className="flex gap-2">
          <button type="button" onClick={() => setTypesOpen(true)} className={secondaryButton}>Vehicle types</button>
          {canManage && !full && <Link to="/fleet/new" className={`${addClass} hover:bg-primary-700`}><Plus size={16} /> Add vehicle</Link>}
          {canManage && full && (
            <button type="button" disabled title={max !== null ? limitFullText('vehicles', max) : undefined} className={`${addClass} opacity-50 cursor-not-allowed`}>
              <Plus size={16} /> Add vehicle
            </button>
          )}
        </div>
      </div>

      <UsageBadge limit="vehicles" />

      {summary && (
        <div className="flex flex-wrap gap-2 text-xs">
          {VEHICLE_STATUSES.map(s => (
            <span key={s} className="rounded-full bg-warm-100 px-2.5 py-1 text-gray-700">{VEHICLE_STATUS[s].label}: {summary.by_status[s] ?? 0}</span>
          ))}
          <span className="rounded-full bg-amber-50 px-2.5 py-1 font-medium text-amber-800">Without driver: {summary.without_driver}</span>
          {summary.rent && (
            <>
              <span className={`rounded-full px-2.5 py-1 font-medium ${summary.rent.total_arrears > 0 ? 'bg-red-50 text-red-700' : 'bg-warm-100 text-gray-700'}`}>
                Total arrears: {fmtMoney(summary.rent.total_arrears)}
              </span>
              <span className="rounded-full bg-warm-100 px-2.5 py-1 text-gray-700">Drivers behind: {summary.rent.drivers_behind}</span>
            </>
          )}
          {(summary.reminders_due ?? 0) > 0 && (
            <Link to="/reminders" className="rounded-full bg-red-50 px-2.5 py-1 font-medium text-red-700 hover:underline">
              Reminders due: {summary.reminders_due}
            </Link>
          )}
        </div>
      )}

      <div className="flex flex-wrap items-end gap-3">
        <div className="relative">
          <Search size={14} className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
          <input
            type="search"
            aria-label="Search vehicles"
            placeholder="Search plate, make, model…"
            value={search}
            onChange={e => { setSearch(e.target.value); setPage(1) }}
            className="h-10 rounded-lg border border-warm-200 pl-9 pr-3 text-sm"
          />
        </div>
        <label className="text-xs text-gray-600">
          <span className="mr-1">Type</span>
          <select aria-label="Type" value={typeId} onChange={e => { setTypeId(e.target.value); setPage(1) }} className={`${inputClass} !w-auto`}>
            <option value="">All</option>
            {(types ?? []).map(t => <option key={t.id} value={t.id}>{t.name}</option>)}
          </select>
        </label>
        <label className="text-xs text-gray-600">
          <span className="mr-1">Status</span>
          <select aria-label="Status" value={status} onChange={e => { setStatus(e.target.value as VehicleStatus | ''); setPage(1) }} className={`${inputClass} !w-auto`}>
            <option value="">All</option>
            {VEHICLE_STATUSES.map(s => <option key={s} value={s}>{VEHICLE_STATUS[s].label}</option>)}
          </select>
        </label>
      </div>

      <DataTable columns={columns} data={data?.data ?? []} isLoading={isLoading} emptyMessage="No vehicles found." />

      {data && data.meta.last_page > 1 && (
        <div className="flex items-center justify-between text-sm text-gray-500">
          <span>Page {data.meta.current_page} of {data.meta.last_page} ({data.meta.total} total)</span>
          <div className="flex gap-2">
            <button disabled={page === 1} onClick={() => setPage(p => p - 1)} className="rounded border border-gray-200 px-3 h-8 disabled:opacity-40 hover:bg-gray-50">Previous</button>
            <button disabled={page === data.meta.last_page} onClick={() => setPage(p => p + 1)} className="rounded border border-gray-200 px-3 h-8 disabled:opacity-40 hover:bg-gray-50">Next</button>
          </div>
        </div>
      )}

      {typesOpen && <VehicleTypesDialog canManage={canManage} onClose={() => setTypesOpen(false)} />}
    </div>
  )
}
