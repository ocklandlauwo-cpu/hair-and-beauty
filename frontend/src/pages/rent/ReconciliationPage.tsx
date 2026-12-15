import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import DataTable from '@/components/ui/DataTable'
import { apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'
import { darToday, fieldErrorsOf, fmtMoney, rentApi, type MethodTotal, type ReconciliationRow } from '@/api/rent'
import ReasonDialog from './ReasonDialog'

type MethodRow = MethodTotal & { id: number }

type Preset = 'today' | 'week' | 'month' | 'last-month' | 'custom'

const PRESETS: { value: Preset; label: string }[] = [
  { value: 'today', label: 'Today' },
  { value: 'week', label: 'This week' },
  { value: 'month', label: 'This month' },
  { value: 'last-month', label: 'Last month' },
  { value: 'custom', label: 'Custom' },
]

/** Y-m-d arithmetic in UTC (the strings are already business-local dates). */
function shift(date: string, days: number): string {
  const d = new Date(`${date}T00:00:00Z`)
  d.setUTCDate(d.getUTCDate() + days)
  return d.toISOString().slice(0, 10)
}

export function presetRange(preset: Exclude<Preset, 'custom'>, today: string): { from: string; to: string } {
  const d = new Date(`${today}T00:00:00Z`)
  if (preset === 'today') return { from: today, to: today }
  if (preset === 'week') return { from: shift(today, -((d.getUTCDay() + 6) % 7)), to: today } // Monday
  const monthStart = today.slice(0, 8) + '01'
  if (preset === 'month') return { from: monthStart, to: today }
  const lastEnd = shift(monthStart, -1)
  return { from: lastEnd.slice(0, 8) + '01', to: lastEnd }
}

function Stat({ label, value, tone }: { label: string; value: string; tone?: 'danger' | 'success' }) {
  const color = tone === 'danger' ? 'text-red-600' : tone === 'success' ? 'text-green-700' : 'text-gray-900'
  return (
    <div className="rounded-2xl border border-warm-200 bg-white p-4">
      <p className="text-xs text-gray-500">{label}</p>
      <p className={`mt-1 text-lg font-semibold ${color}`}>{value}</p>
    </div>
  )
}

function signed(n: number): string {
  return n > 0 ? `+${fmtMoney(n)}` : fmtMoney(n)
}

/** Rent collection reconciliation (Vehicle V4): expected vs approved collections; close a period to lock its payments. */
export default function ReconciliationPage() {
  const qc = useQueryClient()
  const { can } = usePermissions()
  const canClose = can('rent.reconcile')
  const today = darToday()
  const [preset, setPreset] = useState<Preset>('week')
  const [range, setRange] = useState(() => presetRange('week', today))
  const [counted, setCounted] = useState<Record<string, string>>({})
  const [notes, setNotes] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [reopening, setReopening] = useState<ReconciliationRow | null>(null)

  const choose = (p: Preset) => {
    setPreset(p)
    if (p !== 'custom') setRange(presetRange(p, today))
  }

  const valid = range.from !== '' && range.to !== '' && range.from <= range.to && range.to <= today
  const report = useQuery({
    queryKey: ['rent', 'reconciliation', range.from, range.to],
    queryFn: () => rentApi.reconciliationReport(range.from, range.to).then(r => r.data.data),
    enabled: valid,
  })
  const list = useQuery({ queryKey: ['rent', 'reconciliations'], queryFn: () => rentApi.listReconciliations().then(r => r.data.data) })

  useEffect(() => { setCounted({}); setNotes(''); setError(null) }, [range.from, range.to])

  const data = report.data
  const closed = data?.closed ?? null
  // A closed period shows its snapshot; an open one the live figures.
  const methods: MethodTotal[] = closed ? closed.by_method : data?.by_method ?? []
  const countedOf = (code: string): number | null => {
    if (closed) return closed.counted[code] ?? null
    const raw = counted[code]
    return raw === undefined || raw.trim() === '' ? null : Number(raw)
  }
  const countedTotal = useMemo(() => methods.reduce((s, m) => s + (countedOf(m.method) ?? 0), 0), [methods, counted, closed]) // eslint-disable-line react-hooks/exhaustive-deps
  const anyCounted = methods.some(m => countedOf(m.method) !== null)

  const close = useMutation({
    mutationFn: () => rentApi.closeReconciliation({
      from: range.from,
      to: range.to,
      counted: Object.fromEntries(methods.map(m => [m.method, countedOf(m.method)])),
      notes: notes.trim() || null,
    }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['rent'] })
      toast.success('Period closed. Payments in it are now locked.')
    },
    onError: err => {
      const fe = fieldErrorsOf(err)
      setError(fe ? Object.values(fe)[0] : apiErrorMessage(err, 'Could not close the period.'))
    },
  })

  const columns = [
    { key: 'method', header: 'Method', render: (m: MethodRow) => m.name },
    { key: 'count', header: 'Payments', className: 'text-right', render: (m: MethodRow) => m.count },
    { key: 'amount', header: 'Collected', className: 'text-right', render: (m: MethodRow) => fmtMoney(m.amount) },
    {
      key: 'counted', header: 'Counted / statement', className: 'text-right',
      render: (m: MethodRow) => closed || !canClose
        ? fmtMoney(countedOf(m.method))
        : (
          <input
            aria-label={`Counted ${m.name}`} type="number" min="0" step="1" inputMode="numeric"
            value={counted[m.method] ?? ''} onChange={e => setCounted(c => ({ ...c, [m.method]: e.target.value }))}
            className={`${inputClass} w-32 text-right`}
          />
        ),
    },
    {
      key: 'diff', header: 'Difference', className: 'text-right',
      render: (m: MethodRow) => {
        const c = countedOf(m.method)
        if (c === null) return '—'
        const d = c - m.amount
        return <span className={d < 0 ? 'font-semibold text-red-600' : d > 0 ? 'text-amber-700' : 'text-green-700'}>{signed(d)}</span>
      },
    },
  ]

  const listColumns = [
    { key: 'period', header: 'Period', render: (r: ReconciliationRow) => `${r.from} – ${r.to}` },
    { key: 'expected', header: 'Expected', className: 'text-right', render: (r: ReconciliationRow) => fmtMoney(r.expected) },
    { key: 'collected', header: 'Collected', className: 'text-right', render: (r: ReconciliationRow) => fmtMoney(r.collected) },
    { key: 'counted', header: 'Counted', className: 'text-right', render: (r: ReconciliationRow) => fmtMoney(r.counted_total) },
    {
      key: 'state', header: 'Status',
      render: (r: ReconciliationRow) => r.reopened_at
        ? <span className="text-gray-500" title={r.reopen_reason ?? undefined}>Reopened by {r.reopened_by?.name ?? '—'}</span>
        : <span>Closed by {r.closed_by?.name ?? '—'} on {r.closed_at?.slice(0, 10)}</span>,
    },
    ...(canClose
      ? [{ key: 'actions', header: '', render: (r: ReconciliationRow) => (r.reopened_at ? null : <button type="button" onClick={() => setReopening(r)} className={secondaryButton}>Reopen</button>) }]
      : []),
  ]

  const overlapping = (data?.overlaps ?? []).filter(o => o.id !== closed?.id)

  return (
    <div className="space-y-6">
      <div className="space-y-1">
        <Link to="/rent" className="text-sm text-gray-500 hover:underline">← Rent</Link>
        <h1 className="text-xl font-semibold text-gray-900">Rent reconciliation</h1>
        <p className="text-sm text-gray-600">Rent that fell due in the period against approved payments received in it.</p>
      </div>

      <div className="flex flex-wrap items-end gap-3">
        <div className="flex flex-wrap gap-1" role="group" aria-label="Period">
          {PRESETS.map(p => (
            <button key={p.value} type="button" aria-pressed={preset === p.value} onClick={() => choose(p.value)}
              className={`rounded-lg px-3 h-9 text-sm ${preset === p.value ? 'bg-primary-600 text-white' : 'border border-gray-300 bg-white text-gray-700'}`}>
              {p.label}
            </button>
          ))}
        </div>
        <label className="text-sm text-gray-700">From
          <input type="date" aria-label="From" value={range.from} max={today} onChange={e => { setPreset('custom'); setRange(r => ({ ...r, from: e.target.value })) }} className={`${inputClass} ml-2 w-40`} />
        </label>
        <label className="text-sm text-gray-700">To
          <input type="date" aria-label="To" value={range.to} max={today} onChange={e => { setPreset('custom'); setRange(r => ({ ...r, to: e.target.value })) }} className={`${inputClass} ml-2 w-40`} />
        </label>
      </div>

      {!valid && <p role="alert" className="text-sm text-red-600">Choose a period that ends today or earlier, with the start before the end.</p>}

      {closed && (
        <div className="rounded-2xl border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900">
          Closed by {closed.closed_by?.name ?? '—'} on {closed.closed_at?.slice(0, 10)}. Payments dated in this period are locked; the figures below are as closed.
          {closed.notes && <span className="block text-green-800">Notes: {closed.notes}</span>}
        </div>
      )}
      {overlapping.length > 0 && (
        <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
          Part of this period is in a closed reconciliation ({overlapping.map(o => `${o.from} – ${o.to}`).join(', ')}).
        </p>
      )}

      {data && (
        <>
          <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
            <Stat label="Expected" value={fmtMoney(closed ? closed.expected : data.expected)} />
            <Stat label="Collected" value={fmtMoney(closed ? closed.collected : data.collected)} />
            <Stat
              label="Collected − expected"
              value={signed((closed ? closed.collected - closed.expected : data.difference))}
              tone={(closed ? closed.collected - closed.expected : data.difference) < 0 ? 'danger' : 'success'}
            />
            <Stat label={`Waiting for approval (${data.pending.count})`} value={fmtMoney(closed ? closed.pending_amount : data.pending.amount)} />
            <Stat label={`Voided (${data.voided.count})`} value={fmtMoney(data.voided.amount)} />
          </div>

          <section className="space-y-2">
            <h2 className="text-base font-semibold text-gray-900">By payment method</h2>
            <DataTable columns={columns} data={methods.map((m, i) => ({ ...m, id: i }))} emptyMessage="No approved payments in this period." />
            {anyCounted && (
              <p className="text-sm text-gray-700">Counted in total: {fmtMoney(countedTotal)} ({signed(countedTotal - (closed ? closed.collected : data.collected))} against collected)</p>
            )}
          </section>

          {!closed && canClose && overlapping.length === 0 && (
            <section className="space-y-2">
              <label htmlFor="rc-notes" className="text-sm font-medium text-gray-700">Notes (optional)</label>
              <textarea id="rc-notes" rows={2} maxLength={2000} value={notes} onChange={e => setNotes(e.target.value)} className={inputClass} />
              {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
              <button type="button" disabled={close.isPending} onClick={() => { setError(null); close.mutate() }} className={primaryButton}>Close period</button>
              <p className="text-xs text-gray-500">Closing locks payments dated in the period: they cannot be recorded, approved, rejected or voided until it is reopened.</p>
            </section>
          )}
        </>
      )}

      <section className="space-y-2">
        <h2 className="text-base font-semibold text-gray-900">Closed periods</h2>
        <DataTable columns={listColumns} data={list.data ?? []} emptyMessage="No period has been closed yet." />
      </section>

      {reopening && (
        <ReasonDialog
          title="Reopen period" label="Reason" confirmLabel="Reopen"
          description={`${reopening.from} – ${reopening.to}. Payments dated in it can change again.`}
          emptyError="Say why the period is reopened." successMessage="Period reopened."
          submit={reason => rentApi.reopenReconciliation(reopening.id, reason)}
          onClose={() => setReopening(null)}
        />
      )}
    </div>
  )
}
