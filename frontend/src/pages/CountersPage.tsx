import { useState } from 'react'
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Gauge } from 'lucide-react'
import {
  machineReadingsApi, STATUS_LABELS,
  type MachineReading, type ReadingFigures, type ReadingSheet,
} from '@/api/machineReadings'
import type { MachineCounter } from '@/api/services'
import Badge from '@/components/ui/Badge'
import { apiErrorMessage } from '@/lib/utils'
import { usePermissions } from '@/hooks/usePermissions'

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const tzs = (v: string | number) => `TZS ${Number(v).toLocaleString('en-US', { maximumFractionDigits: 0 })}`
const num = (v: number | null) => (v === null ? '—' : v.toLocaleString('en-US'))
const field = 'h-9 w-full rounded-md border border-gray-300 px-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'
const statusVariant = { open: 'default', ok: 'success', needs_review: 'danger', reviewed: 'info' } as const

function Figures({ f }: { f: ReadingFigures }) {
  return (
    <dl className="grid grid-cols-3 gap-x-4 gap-y-1 text-xs sm:grid-cols-6">
      <div><dt className="text-gray-400">Printed</dt><dd className="font-medium">{num(f.actual)}</dd></div>
      <div><dt className="text-gray-400">Paid</dt><dd>{num(f.paid)}</dd></div>
      <div><dt className="text-gray-400">Wastage</dt><dd>{num(f.wastage)}</dd></div>
      <div><dt className="text-gray-400">Internal</dt><dd>{num(f.internal_use)}</dd></div>
      <div><dt className="text-gray-400">Unaccounted</dt><dd className={f.unaccounted !== null && f.unaccounted > 0 ? 'font-semibold text-red-600' : 'font-medium'}>{num(f.unaccounted)}</dd></div>
      <div><dt className="text-gray-400">Potential value</dt><dd>{f.value === null ? '—' : tzs(f.value)}</dd></div>
    </dl>
  )
}

/** One counter's reading for the day: opening, closing, internal use, note; figures; review. */
function CounterRow({ date, assetId, counter, label, suggested, reading, canReview, onSaved }: {
  date: string; assetId: number; counter: MachineCounter; label: string; suggested: number | null
  reading: MachineReading | null; canReview: boolean; onSaved: () => void
}) {
  const locked = reading?.figures.status === 'reviewed'
  const [opening, setOpening] = useState(reading ? String(reading.opening) : suggested === null ? '' : String(suggested))
  const [closing, setClosing] = useState(reading?.closing == null ? '' : String(reading.closing))
  const [internal, setInternal] = useState(reading ? String(reading.internal_use) : '0')
  const [note, setNote] = useState(reading?.note ?? '')
  const [meterReset, setMeterReset] = useState(reading?.meter_reset ?? false)
  const [reviewNote, setReviewNote] = useState('')
  const [showEdits, setShowEdits] = useState(false)
  const { data: edits } = useQuery({
    queryKey: ['machine-readings', 'edits', reading?.id, reading?.edits],
    queryFn: () => machineReadingsApi.edits(reading!.id).then(r => r.data.data),
    enabled: showEdits && !!reading,
  })
  const [error, setError] = useState<string | null>(null)
  const differs = suggested !== null && opening !== '' && Number(opening) !== suggested

  const save = useMutation({
    mutationFn: () => machineReadingsApi.save({
      asset_id: assetId, reading_date: date, counter, opening: Number(opening),
      closing: closing === '' ? null : Number(closing), internal_use: Number(internal || 0),
      meter_reset: meterReset, note: note.trim() || null,
    }),
    onSuccess: () => { setError(null); onSaved() },
    onError: (err) => setError(apiErrorMessage(err, 'Could not save the reading.')),
  })
  const review = useMutation({
    mutationFn: () => machineReadingsApi.review(reading!.id, reviewNote.trim()),
    onSuccess: () => { setError(null); onSaved() },
    onError: (err) => setError(apiErrorMessage(err, 'Could not review the reading.')),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    if (opening === '' || !(Number(opening) >= 0)) { setError('Enter the opening reading.'); return }
    if (closing !== '' && Number(closing) < Number(opening)) { setError('The closing reading cannot be below the opening.'); return }
    if (Number(internal || 0) > 0 && !note.trim()) { setError('Say what the internal-use pages were for.'); return }
    if ((differs || meterReset) && !note.trim()) { setError(meterReset ? 'Say why the meter was reset.' : `The opening differs from the last closing (${suggested}). Add a note.`); return }
    setError(null)
    save.mutate()
  }

  const id = `${assetId}-${counter}`
  return (
    <div className="space-y-3 rounded-lg border border-gray-200 p-3">
      <div className="flex items-center justify-between">
        <span className="text-sm font-medium text-gray-800">{label} counter</span>
        <span className="flex items-center gap-2">
          {reading && reading.edits > 0 && (canReview
            ? <button type="button" onClick={() => setShowEdits(v => !v)} className="text-xs text-amber-700 underline">Edited {reading.edits}×</button>
            : <span className="text-xs text-amber-700">Edited {reading.edits}×</span>)}
          {reading && <Badge variant={statusVariant[reading.figures.status]}>{STATUS_LABELS[reading.figures.status]}</Badge>}
        </span>
      </div>
      <form onSubmit={submit} className="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div>
          <label htmlFor={`op-${id}`} className="text-xs text-gray-500">Opening</label>
          <input id={`op-${id}`} type="number" min={0} disabled={locked} value={opening} onChange={e => setOpening(e.target.value)} className={field} />
        </div>
        <div>
          <label htmlFor={`cl-${id}`} className="text-xs text-gray-500">Closing</label>
          <input id={`cl-${id}`} type="number" min={0} disabled={locked} value={closing} onChange={e => setClosing(e.target.value)} className={field} />
        </div>
        <div>
          <label htmlFor={`in-${id}`} className="text-xs text-gray-500">Internal use (pages)</label>
          <input id={`in-${id}`} type="number" min={0} disabled={locked} value={internal} onChange={e => setInternal(e.target.value)} className={field} />
        </div>
        <div>
          <label htmlFor={`no-${id}`} className="text-xs text-gray-500">Note{differs || meterReset || Number(internal || 0) > 0 ? ' (required)' : ''}</label>
          <input id={`no-${id}`} maxLength={255} disabled={locked} value={note} onChange={e => setNote(e.target.value)} className={field} />
        </div>
        {!locked && (
          <div className="col-span-2 flex items-center justify-between sm:col-span-4">
            <label className="flex items-center gap-2 text-xs text-gray-600">
              <input type="checkbox" checked={meterReset} onChange={e => setMeterReset(e.target.checked)} className="h-3.5 w-3.5 rounded border-gray-300 text-primary-600" />
              Meter reset or replaced
            </label>
            <button type="submit" disabled={save.isPending} className="h-8 rounded-md bg-primary-600 px-3 text-xs font-medium text-white hover:bg-primary-700 disabled:opacity-50">
              {save.isPending ? 'Saving…' : 'Save reading'}
            </button>
          </div>
        )}
      </form>
      {suggested !== null && !reading && <p className="text-xs text-gray-400">Opening filled in from the last closing ({suggested.toLocaleString('en-US')}).</p>}
      {reading && <Figures f={reading.figures} />}
      {showEdits && (
        <ul aria-label="Corrections" className="space-y-1 rounded-md bg-amber-50 p-2 text-xs text-gray-700">
          {(edits ?? []).map((e, i) => (
            <li key={i}>
              {e.changed_at?.slice(0, 16).replace('T', ' ')} · {e.changed_by_name}:{' '}
              {(['opening', 'closing', 'internal_use', 'note'] as const).filter(k => JSON.stringify(e.before[k]) !== JSON.stringify(e.after[k]))
                .map(k => `${k.replace('_', ' ')} ${String(e.before[k] ?? '—')} → ${String(e.after[k] ?? '—')}`).join('; ') || 'saved again'}
            </li>
          ))}
        </ul>
      )}
      {reading?.figures.status === 'reviewed' && (
        <p className="text-xs text-gray-500">Reviewed by {reading.reviewed_by_name}: {reading.review_note}</p>
      )}
      {reading?.figures.status === 'needs_review' && canReview && (
        <div className="flex gap-2">
          <input aria-label={`Review note for ${label}`} placeholder="What explains the gap? e.g. test prints after repair" maxLength={255}
            value={reviewNote} onChange={e => setReviewNote(e.target.value)} className={field} />
          <button type="button" disabled={!reviewNote.trim() || review.isPending} onClick={() => review.mutate()}
            className="h-9 shrink-0 rounded-md border border-gray-300 px-3 text-xs font-medium hover:bg-gray-50 disabled:opacity-50">Mark reviewed</button>
        </div>
      )}
      {error && <p role="alert" className="text-xs text-red-600">{error}</p>}
    </div>
  )
}

function DailySheet() {
  const qc = useQueryClient()
  const [date, setDate] = useState(iso(new Date()))
  const { data, isLoading } = useQuery({
    queryKey: ['machine-readings', date],
    queryFn: () => machineReadingsApi.sheet(date).then(r => r.data.data),
    placeholderData: keepPreviousData,
  })
  const [tolerance, setTolerance] = useState<string | null>(null)
  const saveTolerance = useMutation({
    mutationFn: (t: number) => machineReadingsApi.setTolerance(t),
    onSuccess: () => { setTolerance(null); void qc.invalidateQueries({ queryKey: ['machine-readings'] }) },
  })
  const refresh = () => {
    void qc.invalidateQueries({ queryKey: ['machine-readings'] })
    void qc.invalidateQueries({ queryKey: ['dashboard'] })
  }
  const sheet: ReadingSheet | undefined = data

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-4 rounded-xl border border-warm-200 bg-white p-4">
        <div>
          <label htmlFor="ct-date" className="mb-1 block text-xs font-medium text-gray-500">Day</label>
          <input id="ct-date" type="date" max={iso(new Date())} value={date} disabled={sheet !== undefined && !sheet.can_review}
            onChange={e => setDate(e.target.value)} className="h-9 rounded-md border border-gray-300 px-3 text-sm disabled:bg-gray-50" />
          {sheet !== undefined && !sheet.can_review && <p className="mt-1 text-xs text-gray-400">Readings are recorded for today. The owner corrects past days.</p>}
        </div>
        {sheet?.can_review && (
          <div className="flex items-end gap-2">
            <div>
              <label htmlFor="ct-tol" className="mb-1 block text-xs font-medium text-gray-500">Review gaps over (pages)</label>
              <input id="ct-tol" type="number" min={0} value={tolerance ?? String(sheet.tolerance)} onChange={e => setTolerance(e.target.value)} className="h-9 w-24 rounded-md border border-gray-300 px-3 text-sm" />
            </div>
            {tolerance !== null && Number(tolerance) !== sheet.tolerance && (
              <button type="button" onClick={() => saveTolerance.mutate(Number(tolerance))} className="h-9 rounded-md border border-gray-300 px-3 text-xs font-medium hover:bg-gray-50">Save</button>
            )}
          </div>
        )}
        <p className="ml-auto max-w-sm text-xs text-gray-500">Unaccounted pages are potential lost revenue to look into. A gap is not proof of theft.</p>
      </div>
      {isLoading && <p className="text-sm text-gray-400">Loading…</p>}
      {sheet && sheet.machines.length === 0 && (
        <p className="rounded-xl border border-warm-200 bg-white p-6 text-center text-sm text-gray-400">No machines with counters. Mark a photocopier's counters on the Equipment page.</p>
      )}
      {sheet?.machines.map(m => (
        <section key={m.asset_id} aria-label={`${m.code} ${m.name}`} className="space-y-3 rounded-xl border border-warm-200 bg-white p-4">
          <h2 className="text-sm font-semibold text-gray-900">{m.code} · {m.name}{m.location_name ? <span className="font-normal text-gray-400"> · {m.location_name}</span> : null}</h2>
          {m.counters.map(c => (
            <CounterRow key={`${sheet.date}-${c.counter}-${c.reading?.id ?? 'new'}-${c.reading?.figures.status ?? ''}`} date={sheet.date} assetId={m.asset_id}
              counter={c.counter} label={c.label} suggested={c.suggested_opening} reading={c.reading} canReview={sheet.can_review} onSaved={refresh} />
          ))}
        </section>
      ))}
    </div>
  )
}

function CounterReportView() {
  const today = new Date()
  const [from, setFrom] = useState(iso(new Date(today.getFullYear(), today.getMonth(), 1)))
  const [to, setTo] = useState(iso(today))
  const { data } = useQuery({
    queryKey: ['reports', 'counters', from, to],
    queryFn: () => machineReadingsApi.report({ from, to }).then(r => r.data.data),
    enabled: !!from && !!to && from <= to,
    placeholderData: keepPreviousData,
  })
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3 rounded-xl border border-warm-200 bg-white p-4">
        <div>
          <label htmlFor="cr-from" className="mb-1 block text-xs font-medium text-gray-500">From</label>
          <input id="cr-from" type="date" value={from} max={to} onChange={e => setFrom(e.target.value)} className="h-9 rounded-md border border-gray-300 px-3 text-sm" />
        </div>
        <div>
          <label htmlFor="cr-to" className="mb-1 block text-xs font-medium text-gray-500">To</label>
          <input id="cr-to" type="date" value={to} min={from} onChange={e => setTo(e.target.value)} className="h-9 rounded-md border border-gray-300 px-3 text-sm" />
        </div>
        {data && (
          <p className="ml-auto text-sm text-gray-600">
            Unaccounted: <span className="font-semibold text-gray-900">{data.totals.unaccounted.toLocaleString('en-US')} pages</span> · {tzs(data.totals.value)} · {data.totals.needs_review} to review
          </p>
        )}
      </div>
      <div className="overflow-x-auto rounded-xl border border-warm-200 bg-white">
        <table className="w-full text-sm">
          <thead className="bg-gray-50 text-xs text-gray-500">
            <tr>
              <th className="px-3 py-2 text-left">Day</th><th className="px-3 py-2 text-left">Machine</th><th className="px-3 py-2 text-left">Counter</th>
              <th className="px-3 py-2 text-right">Printed</th><th className="px-3 py-2 text-right">Accounted</th><th className="px-3 py-2 text-right">Unaccounted</th>
              <th className="px-3 py-2 text-right">Value</th><th className="px-3 py-2 text-left">Status</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {(data?.rows ?? []).length === 0 && <tr><td colSpan={8} className="px-3 py-6 text-center text-gray-400">No readings in this period.</td></tr>}
            {data?.rows.map(r => (
              <tr key={r.id}>
                <td className="px-3 py-2">{r.reading_date}</td>
                <td className="px-3 py-2">{r.code}</td>
                <td className="px-3 py-2">{r.counter === 'bw' ? 'B&W' : 'Colour'}</td>
                <td className="px-3 py-2 text-right">{num(r.figures.actual)}</td>
                <td className="px-3 py-2 text-right">{num(r.figures.accounted)}</td>
                <td className="px-3 py-2 text-right">{num(r.figures.unaccounted)}</td>
                <td className="px-3 py-2 text-right">{r.figures.value === null ? '—' : tzs(r.figures.value)}</td>
                <td className="px-3 py-2"><Badge variant={statusVariant[r.figures.status]}>{STATUS_LABELS[r.figures.status]}</Badge></td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  )
}

/** Stationery machine counters: the daily sheet, and (for reviewers) the report. */
export default function CountersPage() {
  const canReport = usePermissions().can('counters.review')
  const [tab, setTab] = useState<'sheet' | 'report'>('sheet')
  return (
    <div className="space-y-4">
      <div>
        <h1 className="flex items-center gap-2 text-xl font-bold text-gray-900"><Gauge size={20} /> Machine Counters</h1>
        <p className="mt-1 text-sm text-gray-500">Record each machine's counter at opening and closing. Pages printed are compared with pages paid for.</p>
      </div>
      {canReport && (
        <div role="tablist" className="flex gap-2 border-b border-gray-200">
          {(['sheet', 'report'] as const).map(t => (
            <button key={t} role="tab" aria-selected={tab === t} onClick={() => setTab(t)}
              className={`-mb-px border-b-2 px-3 py-2 text-sm ${tab === t ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-gray-500'}`}>
              {t === 'sheet' ? 'Daily readings' : 'Report'}
            </button>
          ))}
        </div>
      )}
      {tab === 'sheet' ? <DailySheet /> : <CounterReportView />}
    </div>
  )
}
