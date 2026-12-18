import { useState } from 'react'
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Trash2, Recycle } from 'lucide-react'
import {
  wastageApi, WASTAGE_REASONS, WASTAGE_STATUS_LABELS,
  type WastageEntry, type WastageReason,
} from '@/api/wastage'
import { productsApi } from '@/api/products'
import { locationsApi } from '@/api/locations'
import { machineReadingsApi } from '@/api/machineReadings'
import { usersApi } from '@/api/users'
import type { MachineCounter } from '@/api/services'
import { useAuth } from '@/contexts/AuthContext'
import { usePermissions } from '@/hooks/usePermissions'
import Badge from '@/components/ui/Badge'
import { apiErrorMessage } from '@/lib/utils'

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const tzs = (v: string | number) => `TZS ${Number(v).toLocaleString('en-US', { maximumFractionDigits: 0 })}`
const field = 'mt-1 block h-9 w-full rounded-md border border-gray-300 px-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'
const statusVariant = { pending: 'warning', approved: 'success', rejected: 'default', reversed: 'info' } as const

interface Line { product_id: number | ''; quantity: string }

/** Record wasted materials; they leave stock only when the owner approves. */
function RecordForm({ onDone }: { onDone: () => void }) {
  const { user } = useAuth()
  const isAdmin = user?.role === 'admin'
  const { can } = usePermissions()
  const [date, setDate] = useState(iso(new Date()))
  const [reason, setReason] = useState<WastageReason>('printing_error')
  const [note, setNote] = useState('')
  const [locationId, setLocationId] = useState<number | ''>('')
  const [lines, setLines] = useState<Line[]>([{ product_id: '', quantity: '1' }])
  const [machine, setMachine] = useState('')
  const [pages, setPages] = useState('')
  const [responsible, setResponsible] = useState<number | ''>('')
  const { data: staff } = useQuery({ queryKey: ['users', 'for-wastage'], queryFn: () => usersApi.list().then(r => r.data.data), enabled: can('users.manage') })
  const [error, setError] = useState<string | null>(null)

  const { data: products } = useQuery({ queryKey: ['products', 'all-for-wastage'], queryFn: () => productsApi.list({ per_page: 500 }).then(r => r.data.data) })
  const { data: locations } = useQuery({ queryKey: ['locations'], queryFn: () => locationsApi.list().then(r => r.data.data), enabled: isAdmin })
  // Machines with counters, from today's counter sheet (needs counters.record).
  const { data: sheet } = useQuery({
    queryKey: ['machine-readings', iso(new Date())],
    queryFn: () => machineReadingsApi.sheet(iso(new Date())).then(r => r.data.data),
    enabled: can('counters.record'),
  })
  const machineOptions = (sheet?.machines ?? []).flatMap(m => m.counters.map(c => ({ value: `${m.asset_id}:${c.counter}`, label: `${m.code} · ${c.label}` })))

  const mutation = useMutation({
    mutationFn: () => {
      const [assetId, counter] = machine ? machine.split(':') : [null, null]
      return wastageApi.record({
        entry_date: date, reason, note: note.trim() || null,
        location_id: isAdmin && locationId !== '' ? locationId : undefined,
        asset_id: assetId ? Number(assetId) : null, counter: (counter as MachineCounter | null) ?? null,
        pages: machine ? Number(pages) : null,
        responsible_user_id: responsible === '' ? null : responsible,
        lines: lines.map(l => ({ product_id: Number(l.product_id), quantity: Number(l.quantity) })),
      })
    },
    onSuccess: () => {
      setLines([{ product_id: '', quantity: '1' }]); setNote(''); setMachine(''); setPages(''); setResponsible(''); setError(null)
      onDone()
    },
    onError: (err) => setError(apiErrorMessage(err, 'Could not record the wastage.')),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    if (isAdmin && locationId === '') { setError('Choose the shop.'); return }
    if (lines.some(l => l.product_id === '' || !(Number(l.quantity) > 0))) { setError('Choose a product and a quantity on every line.'); return }
    if (reason === 'other' && !note.trim()) { setError('Describe what was wasted and why.'); return }
    if (machine && !(Number(pages) >= 1)) { setError('Enter the pages wasted on the machine.'); return }
    setError(null)
    mutation.mutate()
  }

  return (
    <form onSubmit={submit} aria-label="Record wastage" className="space-y-3 rounded-xl border border-warm-200 bg-white p-4">
      <h2 className="text-sm font-semibold text-gray-900">Record wastage</h2>
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div>
          <label htmlFor="ws-date" className="text-xs text-gray-500">Date</label>
          <input id="ws-date" type="date" max={iso(new Date())} value={date} onChange={e => setDate(e.target.value)} className={field} />
        </div>
        <div>
          <label htmlFor="ws-reason" className="text-xs text-gray-500">Reason</label>
          <select id="ws-reason" value={reason} onChange={e => setReason(e.target.value as WastageReason)} className={field}>
            {(Object.keys(WASTAGE_REASONS) as WastageReason[]).map(r => <option key={r} value={r}>{WASTAGE_REASONS[r]}</option>)}
          </select>
        </div>
        {isAdmin && (
          <div>
            <label htmlFor="ws-shop" className="text-xs text-gray-500">Shop</label>
            <select id="ws-shop" value={locationId} onChange={e => setLocationId(e.target.value === '' ? '' : Number(e.target.value))} className={field}>
              <option value="">Select…</option>
              {(locations ?? []).filter(l => l.is_active).map(l => <option key={l.id} value={l.id}>{l.name}</option>)}
            </select>
          </div>
        )}
        <div className={isAdmin ? '' : 'col-span-2'}>
          <label htmlFor="ws-note" className="text-xs text-gray-500">Note{reason === 'other' ? ' (required)' : ''}</label>
          <input id="ws-note" maxLength={255} value={note} onChange={e => setNote(e.target.value)} className={field} />
        </div>
      </div>

      {lines.map((l, idx) => (
        <div key={idx} className="flex items-end gap-2">
          <div className="flex-1">
            <label htmlFor={`ws-prod-${idx}`} className="text-xs text-gray-500">Material</label>
            <select id={`ws-prod-${idx}`} value={l.product_id} onChange={e => setLines(ls => ls.map((x, j) => j === idx ? { ...x, product_id: e.target.value === '' ? '' : Number(e.target.value) } : x))} className={field}>
              <option value="">Select…</option>
              {(products ?? []).map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
            </select>
          </div>
          <div className="w-24">
            <label htmlFor={`ws-qty-${idx}`} className="text-xs text-gray-500">Quantity</label>
            <input id={`ws-qty-${idx}`} type="number" min={0} step="any" value={l.quantity} onChange={e => setLines(ls => ls.map((x, j) => j === idx ? { ...x, quantity: e.target.value } : x))} className={field} />
          </div>
          {lines.length > 1 && (
            <button type="button" aria-label={`Remove line ${idx + 1}`} onClick={() => setLines(ls => ls.filter((_, j) => j !== idx))} className="h-9 text-gray-300 hover:text-red-500"><Trash2 size={14} /></button>
          )}
        </div>
      ))}
      <button type="button" onClick={() => setLines(ls => [...ls, { product_id: '', quantity: '1' }])} className="flex items-center gap-1 text-xs font-medium text-primary-700 hover:underline">
        <Plus size={12} /> Add material
      </button>

      {(staff ?? []).length > 0 && (
        <div className="sm:w-1/4">
          <label htmlFor="ws-employee" className="text-xs text-gray-500">Employee responsible (optional)</label>
          <select id="ws-employee" value={responsible} onChange={e => setResponsible(e.target.value === '' ? '' : Number(e.target.value))} className={field}>
            <option value="">Not named</option>
            {(staff ?? []).filter(u => u.is_active).map(u => <option key={u.id} value={u.id}>{u.name}</option>)}
          </select>
        </div>
      )}

      {machineOptions.length > 0 && (
        <div className="grid grid-cols-2 gap-3 sm:w-1/2">
          <div>
            <label htmlFor="ws-machine" className="text-xs text-gray-500">Machine (optional)</label>
            <select id="ws-machine" value={machine} onChange={e => setMachine(e.target.value)} className={field}>
              <option value="">None</option>
              {machineOptions.map(o => <option key={o.value} value={o.value}>{o.label}</option>)}
            </select>
          </div>
          {machine && (
            <div>
              <label htmlFor="ws-pages" className="text-xs text-gray-500">Pages on the counter</label>
              <input id="ws-pages" type="number" min={1} value={pages} onChange={e => setPages(e.target.value)} className={field} />
            </div>
          )}
        </div>
      )}

      {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
      <div className="flex items-center justify-between">
        <p className="text-xs text-gray-500">Stock is reduced only when the owner approves.</p>
        <button type="submit" disabled={mutation.isPending} className="h-9 rounded-md bg-primary-600 px-4 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
          {mutation.isPending ? 'Saving…' : 'Record wastage'}
        </button>
      </div>
    </form>
  )
}

/** One entry with the owner's decision buttons. */
function EntryRow({ entry, canApprove, onChanged }: { entry: WastageEntry; canApprove: boolean; onChanged: () => void }) {
  const [note, setNote] = useState('')
  const [error, setError] = useState<string | null>(null)
  const act = useMutation({
    mutationFn: (action: 'approve' | 'reject' | 'reverse') =>
      action === 'approve' ? wastageApi.approve(entry.id, note.trim() || undefined)
        : action === 'reject' ? wastageApi.reject(entry.id, note.trim()) : wastageApi.reverse(entry.id, note.trim()),
    onSuccess: () => { setNote(''); setError(null); onChanged() },
    onError: (err) => setError(apiErrorMessage(err, 'Could not update the entry.')),
  })
  const decide = entry.status === 'pending' || entry.status === 'approved'

  return (
    <li className="space-y-2 py-3" aria-label={`Wastage ${entry.id}`}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <span className="text-sm font-medium text-gray-800">
          {entry.entry_date} · {entry.reason_label}{entry.location_name ? <span className="font-normal text-gray-400"> · {entry.location_name}</span> : null}
        </span>
        <span className="flex items-center gap-2">
          {entry.total_cost !== null && <span className="text-sm text-gray-700">{tzs(entry.total_cost)}</span>}
          <Badge variant={statusVariant[entry.status]}>{WASTAGE_STATUS_LABELS[entry.status]}</Badge>
        </span>
      </div>
      <p className="text-sm text-gray-600">{entry.lines.map(l => `${Number(l.quantity).toLocaleString('en-US')} ${l.unit ?? ''} ${l.product_name}`.replace(/\s+/g, ' ')).join(', ')}</p>
      <p className="text-xs text-gray-400">
        Recorded by {entry.recorded_by_name}{entry.responsible_name ? ` · employee ${entry.responsible_name}` : ''}
        {entry.asset_code ? ` · ${entry.asset_code} ${entry.pages} pages` : ''}{entry.note ? ` · ${entry.note}` : ''}
        {entry.decided_by_name ? ` · ${entry.status === 'rejected' ? 'rejected' : 'approved'} by ${entry.decided_by_name}${entry.decision_note ? `: ${entry.decision_note}` : ''}` : ''}
        {entry.reverse_note ? ` · reversed: ${entry.reverse_note}` : ''}
      </p>
      {canApprove && decide && (
        <div className="flex flex-wrap gap-2">
          <input aria-label={`Decision note for wastage ${entry.id}`} placeholder={entry.status === 'pending' ? 'Note (required to reject)' : 'Why reverse? (required)'}
            maxLength={255} value={note} onChange={e => setNote(e.target.value)} className="h-8 flex-1 rounded-md border border-gray-300 px-2 text-xs" />
          {entry.status === 'pending' ? (
            <>
              <button type="button" disabled={act.isPending} onClick={() => act.mutate('approve')} className="h-8 rounded-md bg-primary-600 px-3 text-xs font-medium text-white disabled:opacity-50">Approve</button>
              <button type="button" disabled={act.isPending || !note.trim()} onClick={() => act.mutate('reject')} className="h-8 rounded-md border border-gray-300 px-3 text-xs font-medium disabled:opacity-50">Reject</button>
            </>
          ) : (
            <button type="button" disabled={act.isPending || !note.trim()} onClick={() => act.mutate('reverse')} className="h-8 rounded-md border border-gray-300 px-3 text-xs font-medium disabled:opacity-50">Reverse</button>
          )}
        </div>
      )}
      {error && <p role="alert" className="text-xs text-red-600">{error}</p>}
    </li>
  )
}

function WastageReportView() {
  const today = new Date()
  const [from, setFrom] = useState(iso(new Date(today.getFullYear(), today.getMonth(), 1)))
  const [to, setTo] = useState(iso(today))
  const { data } = useQuery({
    queryKey: ['reports', 'wastage', from, to],
    queryFn: () => wastageApi.report({ from, to }).then(r => r.data.data),
    enabled: !!from && !!to && from <= to,
    placeholderData: keepPreviousData,
  })
  const table = (title: string, rows: Array<{ label: string; cost: string; entries?: number; quantity?: string }>) => (
    <section className="rounded-xl border border-warm-200 bg-white p-4">
      <h3 className="text-sm font-semibold text-gray-700">{title}</h3>
      {rows.length === 0 ? <p className="mt-2 text-sm text-gray-400">Nothing approved.</p> : (
        <ul className="mt-2 divide-y divide-gray-100 text-sm">
          {rows.map(r => (
            <li key={r.label} className="flex justify-between py-1.5">
              <span>{r.label}{r.quantity ? <span className="text-gray-400"> · {Number(r.quantity).toLocaleString('en-US')}</span> : null}</span>
              <span className="tabular-nums">{tzs(r.cost)}</span>
            </li>
          ))}
        </ul>
      )}
    </section>
  )
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3 rounded-xl border border-warm-200 bg-white p-4">
        <div>
          <label htmlFor="wr-from" className="mb-1 block text-xs font-medium text-gray-500">From</label>
          <input id="wr-from" type="date" value={from} max={to} onChange={e => setFrom(e.target.value)} className="h-9 rounded-md border border-gray-300 px-3 text-sm" />
        </div>
        <div>
          <label htmlFor="wr-to" className="mb-1 block text-xs font-medium text-gray-500">To</label>
          <input id="wr-to" type="date" value={to} min={from} onChange={e => setTo(e.target.value)} className="h-9 rounded-md border border-gray-300 px-3 text-sm" />
        </div>
        {data && <p className="ml-auto text-sm text-gray-600">Approved wastage: <span className="font-semibold text-gray-900">{tzs(data.total_cost)}</span> in {data.entries} entries</p>}
      </div>
      {data && (
        <div className="grid gap-4 md:grid-cols-2">
          {table('By reason', data.by_reason)}
          {table('By material', data.by_material)}
          {table('By employee', data.by_employee)}
          {table('By machine', data.by_machine)}
        </div>
      )}
    </div>
  )
}

/** Stationery wastage: staff record, the owner approves; report for approvers. */
export default function WastagePage() {
  const qc = useQueryClient()
  const canApprove = usePermissions().can('wastage.approve')
  const [tab, setTab] = useState<'entries' | 'report'>('entries')
  const { data: entries, isLoading } = useQuery({ queryKey: ['wastage'], queryFn: () => wastageApi.list().then(r => r.data.data) })
  const refresh = () => {
    void qc.invalidateQueries({ queryKey: ['wastage'] })
    void qc.invalidateQueries({ queryKey: ['stock'] })
    void qc.invalidateQueries({ queryKey: ['dashboard'] })
    void qc.invalidateQueries({ queryKey: ['machine-readings'] })
  }

  return (
    <div className="space-y-4">
      <div>
        <h1 className="flex items-center gap-2 text-xl font-bold text-gray-900"><Recycle size={20} /> Wastage</h1>
        <p className="mt-1 text-sm text-gray-500">Spoiled materials, with a reason. The owner approves each entry before stock goes down.</p>
      </div>
      {canApprove && (
        <div role="tablist" className="flex gap-2 border-b border-gray-200">
          {(['entries', 'report'] as const).map(t => (
            <button key={t} role="tab" aria-selected={tab === t} onClick={() => setTab(t)}
              className={`-mb-px border-b-2 px-3 py-2 text-sm ${tab === t ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-gray-500'}`}>
              {t === 'entries' ? 'Entries' : 'Report'}
            </button>
          ))}
        </div>
      )}
      {tab === 'entries' ? (
        <>
          <RecordForm onDone={refresh} />
          <section className="rounded-xl border border-warm-200 bg-white px-4">
            {isLoading && <p className="py-4 text-sm text-gray-400">Loading…</p>}
            {entries && entries.length === 0 && <p className="py-6 text-center text-sm text-gray-400">No wastage recorded.</p>}
            <ul className="divide-y divide-gray-100">
              {entries?.map(e => <EntryRow key={`${e.id}-${e.status}`} entry={e} canApprove={canApprove} onChanged={refresh} />)}
            </ul>
          </section>
        </>
      ) : <WastageReportView />}
    </div>
  )
}
