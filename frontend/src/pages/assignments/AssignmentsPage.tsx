import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Plus } from 'lucide-react'
import { fleetApi, type AssignmentRow } from '@/api/fleet'
import DataTable from '@/components/ui/DataTable'
import { usePermissions } from '@/hooks/usePermissions'
import { secondaryButton } from '@/components/platform/platformUi'
import AssignDialog from './AssignDialog'
import EndAssignmentDialog from './EndAssignmentDialog'

const day = (s: string | null) => (s ? s.slice(0, 10) : '—')

export default function AssignmentsPage() {
  const { can } = usePermissions()
  const canManage = can('assignments.manage')
  const [tab, setTab] = useState<'current' | 'history'>('current')
  const [page, setPage] = useState(1)
  const [assignOpen, setAssignOpen] = useState(false)
  const [ending, setEnding] = useState<AssignmentRow | null>(null)

  const params = { open: tab === 'current' ? 1 : 0, page } as const
  const { data, isLoading } = useQuery({
    queryKey: ['assignments', params],
    queryFn: () => fleetApi.listAssignments(params).then(r => r.data),
  })

  const columns = [
    {
      key: 'vehicle', header: 'Vehicle',
      render: (a: AssignmentRow) => a.vehicle ? <Link to={`/fleet/${a.vehicle.id}`} className="font-medium text-primary-700 hover:underline">{a.vehicle.plate_number}</Link> : '—',
    },
    {
      key: 'driver', header: 'Driver',
      render: (a: AssignmentRow) => a.driver ? <Link to={`/drivers/${a.driver.id}`} className="text-primary-700 hover:underline">{a.driver.full_name}</Link> : '—',
    },
    { key: 'start', header: 'Start date', render: (a: AssignmentRow) => day(a.starts_on) },
    ...(tab === 'history'
      ? [
          { key: 'end', header: 'End date', render: (a: AssignmentRow) => day(a.ends_on) },
          { key: 'reason', header: 'Reason', render: (a: AssignmentRow) => a.end_reason ?? '—' },
          { key: 'km', header: 'Mileage (km)', render: (a: AssignmentRow) => a.start_mileage == null && a.end_mileage == null ? '—' : `${a.start_mileage?.toLocaleString('en-US') ?? '?'} → ${a.end_mileage?.toLocaleString('en-US') ?? '…'}` },
        ]
      : canManage
        ? [{ key: 'actions', header: '', render: (a: AssignmentRow) => <button type="button" onClick={() => setEnding(a)} className={secondaryButton}>End</button> }]
        : []),
  ]

  const tabClass = (active: boolean) =>
    `rounded-lg px-3 h-9 text-sm font-medium ${active ? 'bg-primary-600 text-white' : 'bg-warm-100 text-gray-700 hover:bg-warm-200'}`

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold text-gray-900">Assignments</h1>
        {canManage && (
          <button type="button" onClick={() => setAssignOpen(true)} className="flex items-center gap-2 rounded-xl bg-primary-600 px-4 h-10 text-sm font-semibold text-white hover:bg-primary-700">
            <Plus size={16} /> Assign driver
          </button>
        )}
      </div>

      <div className="flex gap-2">
        <button type="button" onClick={() => { setTab('current'); setPage(1) }} className={tabClass(tab === 'current')}>Current</button>
        <button type="button" onClick={() => { setTab('history'); setPage(1) }} className={tabClass(tab === 'history')}>History</button>
      </div>

      <DataTable columns={columns} data={data?.data ?? []} isLoading={isLoading} emptyMessage={tab === 'current' ? 'No current assignments.' : 'No past assignments.'} />

      {data && data.meta.last_page > 1 && (
        <div className="flex items-center justify-between text-sm text-gray-500">
          <span>Page {data.meta.current_page} of {data.meta.last_page} ({data.meta.total} total)</span>
          <div className="flex gap-2">
            <button disabled={page === 1} onClick={() => setPage(p => p - 1)} className="rounded border border-gray-200 px-3 h-8 disabled:opacity-40 hover:bg-gray-50">Previous</button>
            <button disabled={page === data.meta.last_page} onClick={() => setPage(p => p + 1)} className="rounded border border-gray-200 px-3 h-8 disabled:opacity-40 hover:bg-gray-50">Next</button>
          </div>
        </div>
      )}

      {assignOpen && <AssignDialog onClose={() => setAssignOpen(false)} />}
      {ending && <EndAssignmentDialog assignment={ending} onClose={() => setEnding(null)} />}
    </div>
  )
}
