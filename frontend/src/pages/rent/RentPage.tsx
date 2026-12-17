import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Plus } from 'lucide-react'
import DataTable from '@/components/ui/DataTable'
import Badge from '@/components/ui/Badge'
import { inputClass, secondaryButton } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'
import { fmtMoney, fmtRent, rentApi, type AssignmentWithoutAgreement, type RentListParams, type RentRow } from '@/api/rent'
import AddAgreementDialog from './AddAgreementDialog'
import RecordPaymentDialog from './RecordPaymentDialog'
import PendingPaymentsPanel from './PendingPaymentsPanel'

function Stat({ label, value, tone }: { label: string; value: string; tone?: 'danger' }) {
  return (
    <div className="rounded-2xl border border-warm-200 bg-white px-4 py-3">
      <p className="text-xs font-medium uppercase tracking-wide text-gray-500">{label}</p>
      <p className={`mt-1 text-lg font-semibold ${tone === 'danger' ? 'text-red-600' : 'text-gray-900'}`}>{value}</p>
    </div>
  )
}

export default function RentPage() {
  const { can } = usePermissions()
  const canManage = can('rent.manage')
  const canRecord = can('payments.record')
  const canApprove = can('payments.approve')
  const canApproveSuspension = can('suspensions.approve')
  const [status, setStatus] = useState<'all' | 'active' | 'ended' | 'completed' | 'cancelled'>('all')
  const [behind, setBehind] = useState(false)
  const [search, setSearch] = useState('')
  const [adding, setAdding] = useState<AssignmentWithoutAgreement | null>(null)
  const [paying, setPaying] = useState<{ agreementId?: number } | null>(null)

  const params: RentListParams = { status, ...(behind ? { behind: 1 as const } : {}), ...(search.trim() ? { search: search.trim() } : {}) }
  const { data, isLoading } = useQuery({
    queryKey: ['rent', 'agreements', params],
    queryFn: () => rentApi.listAgreements(params).then(r => r.data),
  })
  const totals = data?.totals
  const missing = data?.without_agreement ?? []
  const { data: sms } = useQuery({
    queryKey: ['sms-usage'],
    queryFn: () => rentApi.smsUsage().then(r => r.data.data),
    staleTime: 60_000,
  })

  const columns = [
    {
      key: 'driver', header: 'Driver',
      render: (r: RentRow) => (
        <Link to={`/rent/${r.id}`} className="font-medium text-primary-700 hover:underline">{r.driver?.full_name ?? '—'}</Link>
      ),
    },
    { key: 'phone', header: 'Phone', render: (r: RentRow) => r.driver?.phone ?? '—' },
    {
      key: 'vehicle', header: 'Vehicle',
      render: (r: RentRow) => (
        <>
          {r.vehicle?.plate_number ?? '—'}
          {r.kind === 'rent_to_own' && <span className="ml-1 rounded-full bg-primary-50 px-2 py-0.5 text-xs text-primary-700">Rent-to-own</span>}
        </>
      ),
    },
    { key: 'rent', header: 'Rent', render: (r: RentRow) => fmtRent(r.current_term) },
    { key: 'due', header: 'Due to date', className: 'text-right', render: (r: RentRow) => fmtMoney(r.due_to_date) },
    {
      key: 'paid', header: 'Paid', className: 'text-right',
      render: (r: RentRow) => (
        <>
          {fmtMoney(r.paid)}
          {r.pending > 0 && <span className="block text-xs text-amber-700">+{fmtMoney(r.pending)} pending</span>}
        </>
      ),
    },
    {
      key: 'arrears', header: 'Arrears', className: 'text-right',
      render: (r: RentRow) => <span className={r.arrears > 0 ? 'font-semibold text-red-600' : ''}>{fmtMoney(r.arrears)}</span>,
    },
    { key: 'ahead', header: 'Ahead', className: 'text-right', render: (r: RentRow) => fmtMoney(r.ahead) },
    { key: 'remaining', header: 'Remaining to own', className: 'text-right', render: (r: RentRow) => (r.contract ? fmtMoney(r.contract.remaining) : '—') },
    { key: 'overdue', header: 'Days overdue', className: 'text-right', render: (r: RentRow) => (r.days_overdue > 0 ? r.days_overdue : '—') },
    { key: 'status', header: 'Status', render: (r: RentRow) => (r.status === 'cancelled' ? <Badge variant="danger">Cancelled</Badge> : r.status === 'ended' ? <Badge>Ended</Badge> : r.status === 'completed' ? <Badge variant="info">Transferred</Badge> : <Badge variant="success">Active</Badge>) },
    ...(canRecord
      ? [{ key: 'actions', header: '', render: (r: RentRow) => <button type="button" onClick={() => setPaying({ agreementId: r.id })} className={secondaryButton}>Record payment</button> }]
      : []),
  ]

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-baseline gap-3">
          <h1 className="text-xl font-semibold text-gray-900">Rent</h1>
          {sms && (
            <span className="text-sm text-gray-500">{sms.enabled ? `SMS left: ${sms.left.toLocaleString('en-US')}` : 'Payment SMS not available'}</span>
          )}
        </div>
        <div className="flex flex-wrap items-center gap-2">
        <Link to="/rent/reconciliation" className={secondaryButton + ' inline-flex items-center'}>Reconcile</Link>
        {canRecord && (
          <button type="button" onClick={() => setPaying({})} className="flex items-center gap-2 rounded-xl bg-primary-600 px-4 h-10 text-sm font-semibold text-white hover:bg-primary-700">
            <Plus size={16} /> Record payment
          </button>
        )}
        </div>
      </div>

      {canApprove && <PendingPaymentsPanel />}
      {canApproveSuspension && (totals?.pending_suspensions ?? 0) > 0 && (
        <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
          Suspensions waiting for approval: {totals?.pending_suspensions}. Open the driver's agreement to approve or reject.
        </p>
      )}

      <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
        <Stat label="Total arrears" value={fmtMoney(totals?.arrears ?? 0)} tone={(totals?.arrears ?? 0) > 0 ? 'danger' : undefined} />
        <Stat label="Of which from ended" value={fmtMoney(totals?.arrears_from_ended ?? 0)} />
        <Stat label="Ahead" value={fmtMoney(totals?.ahead ?? 0)} />
        <Stat label="Drivers behind" value={String(totals?.drivers_behind ?? 0)} />
        <Stat label={`Waiting for approval (${totals?.pending_count ?? 0})`} value={fmtMoney(totals?.pending_amount ?? 0)} />
      </div>

      {missing.length > 0 && (
        <div className="rounded-2xl border border-yellow-200 bg-yellow-50 p-4">
          <p className="text-sm font-medium text-yellow-900">
            {missing.length === 1 ? '1 assignment has no rent agreement' : `${missing.length} assignments have no rent agreement`}
          </p>
          <ul className="mt-2 space-y-1">
            {missing.map(m => (
              <li key={m.assignment_id} className="flex flex-wrap items-center justify-between gap-2 text-sm text-yellow-900">
                <span>{m.driver?.full_name ?? '—'} · {m.vehicle?.plate_number ?? '—'} · since {m.starts_on}</span>
                {canManage && (
                  <button type="button" onClick={() => setAdding(m)} className={secondaryButton}>Add agreement</button>
                )}
              </li>
            ))}
          </ul>
        </div>
      )}

      <div className="flex flex-wrap items-end gap-3">
        <label className="text-sm text-gray-700">
          <span className="mb-1 block text-xs font-medium text-gray-500">Status</span>
          <select aria-label="Status" value={status} onChange={e => setStatus(e.target.value as typeof status)} className={inputClass}>
            <option value="all">All</option>
            <option value="active">Active</option>
            <option value="ended">Ended</option>
            <option value="completed">Transferred</option>
            <option value="cancelled">Cancelled (entered by mistake)</option>
          </select>
        </label>
        <label className="flex h-10 items-center gap-2 text-sm text-gray-700">
          <input type="checkbox" checked={behind} onChange={e => setBehind(e.target.checked)} /> Behind only
        </label>
        <input type="search" aria-label="Search driver, phone or plate" placeholder="Search driver, phone or plate" value={search} onChange={e => setSearch(e.target.value)} className={`${inputClass} max-w-xs`} />
      </div>

      <DataTable columns={columns} data={data?.data ?? []} isLoading={isLoading} emptyMessage="No rent agreements." />

      {adding && <AddAgreementDialog assignment={adding} onClose={() => setAdding(null)} />}
      {paying && <RecordPaymentDialog agreementId={paying.agreementId} onClose={() => setPaying(null)} />}
    </div>
  )
}
