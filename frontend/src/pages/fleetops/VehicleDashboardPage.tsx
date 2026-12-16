import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import DataTable from '@/components/ui/DataTable'
import { inputClass } from '@/components/platform/platformUi'
import { VEHICLE_STATUS, VEHICLE_STATUSES } from '@/components/fleet/StatusBadge'
import { darToday, fmtMoney } from '@/api/rent'
import { fleetReportsApi, type DashboardVehicleRow } from '@/api/fleetReports'
import { presetRange } from '@/pages/rent/ReconciliationPage'

type PerfRow = DashboardVehicleRow & { id: number }

type Preset = 'month' | 'last-month' | 'year' | 'custom'

const PRESETS: { value: Preset; label: string }[] = [
  { value: 'month', label: 'This month' },
  { value: 'last-month', label: 'Last month' },
  { value: 'year', label: 'This year' },
  { value: 'custom', label: 'Custom' },
]

function rangeOf(p: Exclude<Preset, 'custom'>, today: string) {
  return p === 'year' ? { from: `${today.slice(0, 4)}-01-01`, to: today } : presetRange(p, today)
}

function Card({ label, value, tone, hint }: { label: string; value: string; tone?: 'danger' | 'success'; hint?: string }) {
  const color = tone === 'danger' ? 'text-red-600' : tone === 'success' ? 'text-green-700' : 'text-gray-900'
  return (
    <div className="rounded-2xl border border-warm-200 bg-white p-4">
      <p className="text-xs text-gray-500">{label}</p>
      <p className={`mt-1 text-lg font-semibold ${color}`}>{value}</p>
      {hint && <p className="mt-0.5 text-xs text-gray-500">{hint}</p>}
    </div>
  )
}

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

/** Six months of collected rent and business expenses as plain CSS bars. */
function Trend({ trend }: { trend: { month: string; collected: number | null; expenses: number | null }[] }) {
  const max = Math.max(1, ...trend.flatMap(m => [m.collected ?? 0, m.expenses ?? 0]))
  const showCollected = trend.some(m => m.collected !== null)
  const showExpenses = trend.some(m => m.expenses !== null)
  return (
    <section aria-label="Last six months" className="space-y-2 rounded-2xl border border-warm-200 bg-white p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="text-base font-semibold text-gray-900">Last six months</h2>
        <div className="flex gap-3 text-xs text-gray-600">
          {showCollected && <span className="flex items-center gap-1"><span className="inline-block h-2.5 w-2.5 rounded-sm bg-primary-600" /> Rent collected</span>}
          {showExpenses && <span className="flex items-center gap-1"><span className="inline-block h-2.5 w-2.5 rounded-sm bg-amber-500" /> Expenses</span>}
        </div>
      </div>
      <div className="flex h-40 items-end gap-3">
        {trend.map(m => (
          <div key={m.month} className="flex flex-1 flex-col items-center gap-1">
            <div className="flex h-32 w-full items-end justify-center gap-1">
              {m.collected !== null && (
                <div title={`Rent collected ${fmtMoney(m.collected)}`} className="w-1/3 rounded-t bg-primary-600" style={{ height: `${(m.collected / max) * 100}%` }} />
              )}
              {m.expenses !== null && (
                <div title={`Expenses ${fmtMoney(m.expenses)}`} className="w-1/3 rounded-t bg-amber-500" style={{ height: `${(m.expenses / max) * 100}%` }} />
              )}
            </div>
            <span className="text-xs text-gray-500">{MONTHS[Number(m.month.slice(5, 7)) - 1]}</span>
          </div>
        ))}
      </div>
    </section>
  )
}

/** Vehicle V6: the home page of a vehicle business. */
export default function VehicleDashboardPage() {
  const today = darToday()
  const [preset, setPreset] = useState<Preset>('month')
  const [range, setRange] = useState(() => rangeOf('month', today))
  const valid = range.from !== '' && range.to !== '' && range.from <= range.to && range.to <= today

  const { data: d, isError } = useQuery({
    queryKey: ['vehicle-dashboard', range.from, range.to],
    queryFn: () => fleetReportsApi.dashboard(range).then(r => r.data.data),
    enabled: valid,
  })

  const choose = (p: Preset) => {
    setPreset(p)
    if (p !== 'custom') setRange(rangeOf(p, today))
  }

  const todo = d ? [
    { n: d.todo.pending_payments, label: 'payments waiting for approval', to: '/rent' },
    { n: d.todo.pending_suspensions, label: 'suspensions waiting for approval', to: '/rent' },
    { n: d.todo.reminders_due, label: 'reminders due', to: '/reminders' },
    { n: d.todo.open_incidents, label: 'open incidents', to: '/incidents' },
  ].filter(t => t.n !== null && t.n > 0) : []

  const columns = [
    {
      key: 'vehicle', header: 'Vehicle',
      render: (r: PerfRow) => r.vehicle
        ? <Link to={`/fleet/${r.vehicle.id}`} className="font-medium text-primary-700 hover:underline">{r.vehicle.plate_number}</Link>
        : <span className="text-gray-500">Whole business</span>,
    },
    { key: 'status', header: 'Status', render: (r: PerfRow) => (r.vehicle ? VEHICLE_STATUS[r.vehicle.status]?.label ?? r.vehicle.status : '—') },
    { key: 'collected', header: 'Rent collected', className: 'text-right', render: (r: PerfRow) => fmtMoney(r.collected) },
    { key: 'expenses', header: 'Expenses', className: 'text-right', render: (r: PerfRow) => fmtMoney(r.expenses) },
    {
      key: 'net', header: 'Net', className: 'text-right',
      render: (r: PerfRow) => <span className={r.net < 0 ? 'font-semibold text-red-600' : 'font-semibold text-green-700'}>{fmtMoney(r.net)}</span>,
    },
    { key: 'arrears', header: 'Arrears today', className: 'text-right', render: (r: PerfRow) => <span className={r.arrears > 0 ? 'text-red-600' : ''}>{fmtMoney(r.arrears)}</span> },
  ]

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold text-gray-900">Dashboard</h1>
        <div className="flex flex-wrap items-center gap-2">
          <div className="flex flex-wrap gap-1" role="group" aria-label="Period">
            {PRESETS.map(p => (
              <button key={p.value} type="button" aria-pressed={preset === p.value} onClick={() => choose(p.value)}
                className={`rounded-lg px-3 h-9 text-sm ${preset === p.value ? 'bg-primary-600 text-white' : 'border border-gray-300 bg-white text-gray-700'}`}>
                {p.label}
              </button>
            ))}
          </div>
          {preset === 'custom' && (
            <>
              <input type="date" aria-label="From" value={range.from} max={today} onChange={e => setRange(r => ({ ...r, from: e.target.value }))} className={`${inputClass} w-40`} />
              <input type="date" aria-label="To" value={range.to} max={today} onChange={e => setRange(r => ({ ...r, to: e.target.value }))} className={`${inputClass} w-40`} />
            </>
          )}
        </div>
      </div>

      {!valid && <p role="alert" className="text-sm text-red-600">Choose a period that ends today or earlier, with the start before the end.</p>}
      {isError && <p role="alert" className="text-sm text-red-600">Could not load the dashboard.</p>}

      {d && (
        <>
          <p className="text-sm text-gray-600">{d.period.from} – {d.period.to}</p>

          {todo.length > 0 && (
            <ul aria-label="To do" className="flex flex-wrap gap-2">
              {todo.map(t => (
                <li key={t.label}>
                  <Link to={t.to} className="inline-block rounded-full bg-amber-50 px-3 py-1 text-sm font-medium text-amber-800 hover:underline">{t.n} {t.label}</Link>
                </li>
              ))}
            </ul>
          )}

          <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
            {d.money && (
              <>
                <Card label="Rent expected" value={fmtMoney(d.money.expected)} hint="Fell due in the period" />
                <Card label="Rent collected" value={fmtMoney(d.money.collected)} hint="Approved payments" />
                <Card label="Arrears today" value={fmtMoney(d.money.arrears)} tone={d.money.arrears > 0 ? 'danger' : undefined} />
              </>
            )}
            {d.spending && <Card label="Expenses" value={fmtMoney(d.spending.expenses)} hint="Paid by the business" />}
            {d.surplus !== null && <Card label="Cash surplus" value={fmtMoney(d.surplus)} tone={d.surplus < 0 ? 'danger' : 'success'} hint="Collected − expenses" />}
            {d.money && d.money.pending_amount > 0 && <Card label="Waiting for approval" value={fmtMoney(d.money.pending_amount)} />}
            {d.money && (d.money.remaining_to_own ?? 0) > 0 && <Card label="Remaining on rent-to-own" value={fmtMoney(d.money.remaining_to_own)} hint="Still to be paid on active contracts" />}
          </div>

          <div className="flex flex-wrap gap-2 text-xs">
            <span className="rounded-full bg-warm-100 px-2.5 py-1 text-gray-700">Vehicles: {d.fleet.vehicles}</span>
            {VEHICLE_STATUSES.filter(s => (d.fleet.by_status[s] ?? 0) > 0).map(s => (
              <span key={s} className="rounded-full bg-warm-100 px-2.5 py-1 text-gray-700">{VEHICLE_STATUS[s].label}: {d.fleet.by_status[s]}</span>
            ))}
            <span className="rounded-full bg-warm-100 px-2.5 py-1 text-gray-700">Active drivers: {d.fleet.active_drivers}</span>
            {d.fleet.without_driver > 0 && <span className="rounded-full bg-amber-50 px-2.5 py-1 font-medium text-amber-800">Without driver: {d.fleet.without_driver}</span>}
          </div>

          <Trend trend={d.trend} />

          {d.vehicles && (
            <section className="space-y-2">
              <h2 className="text-base font-semibold text-gray-900">Vehicle performance</h2>
              <DataTable columns={columns} data={d.vehicles.map((r, i) => ({ ...r, id: i }))} emptyMessage="No vehicles yet." />
            </section>
          )}
        </>
      )}
    </div>
  )
}
