import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Pencil, Plus, Wrench, X } from 'lucide-react'
import {
  assetsApi, ASSET_KIND_LABELS, ASSET_STATUS_LABELS, MAINTENANCE_KIND_LABELS,
  type Asset, type AssetKind, type AssetStatus, type MaintenanceKind,
} from '@/api/assets'
import { locationsApi } from '@/api/locations'
import DataTable from '@/components/ui/DataTable'
import Badge from '@/components/ui/Badge'
import { apiErrorMessage } from '@/lib/utils'

const input = 'mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'
const label = 'block text-sm font-medium text-gray-700'
const tzs = (v: string | number) => `TZS ${Number(v).toLocaleString('en-US', { maximumFractionDigits: 0 })}`
const todayIso = () => new Date().toISOString().split('T')[0]

function Modal({ title, onClose, children }: { title: string; onClose: () => void; children: React.ReactNode }) {
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40" role="dialog" aria-modal="true" aria-label={title}>
      <div className="max-h-[90vh] w-full max-w-lg space-y-4 overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div className="flex items-center justify-between">
          <h2 className="text-base font-semibold text-gray-900">{title}</h2>
          <button type="button" onClick={onClose} aria-label="Close dialog" className="text-gray-400 hover:text-gray-600"><X size={18} /></button>
        </div>
        {children}
      </div>
    </div>
  )
}

/** Add or edit an asset. */
function AssetForm({ asset, onClose }: { asset: Asset | null; onClose: () => void }) {
  const qc = useQueryClient()
  const { data: locations } = useQuery({ queryKey: ['locations'], queryFn: () => locationsApi.list().then(r => r.data.data) })
  const [f, setF] = useState({
    location_id: asset ? String(asset.location_id) : '',
    code: asset?.code ?? '', name: asset?.name ?? '', kind: (asset?.kind ?? 'photocopier') as AssetKind,
    serial_number: asset?.serial_number ?? '', purchase_date: asset?.purchase_date ?? todayIso(),
    cost: asset ? String(Number(asset.cost)) : '', residual_value: asset ? String(Number(asset.residual_value)) : '0',
    useful_life_months: asset ? String(asset.useful_life_months) : '60', warranty_expires_on: asset?.warranty_expires_on ?? '',
    status: (asset?.status ?? 'in_use') as AssetStatus,
    has_bw_counter: asset?.has_bw_counter ?? false, has_colour_counter: asset?.has_colour_counter ?? false,
    notes: asset?.notes ?? '',
  })
  const [error, setError] = useState<string | null>(null)
  const set = (patch: Partial<typeof f>) => setF(prev => ({ ...prev, ...patch }))
  const printer = f.kind === 'photocopier' || f.kind === 'printer'

  const mutation = useMutation({
    mutationFn: () => {
      const payload = {
        location_id: Number(f.location_id), code: f.code.trim(), name: f.name.trim(), kind: f.kind,
        serial_number: f.serial_number.trim() || null, purchase_date: f.purchase_date, cost: Number(f.cost),
        residual_value: Number(f.residual_value || 0), useful_life_months: Number(f.useful_life_months),
        warranty_expires_on: f.warranty_expires_on || null, status: f.status,
        has_bw_counter: printer && f.has_bw_counter, has_colour_counter: printer && f.has_colour_counter,
        notes: f.notes.trim() || null,
      }
      return asset ? assetsApi.update(asset.id, payload) : assetsApi.create(payload)
    },
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ['assets'] }); onClose() },
    onError: (err) => setError(apiErrorMessage(err, 'Could not save the asset.')),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    if (!f.location_id || !f.code.trim() || !f.name.trim()) { setError('Enter the shop, code and name.'); return }
    if (!(Number(f.cost) >= 0) || f.cost === '') { setError('Enter the purchase cost.'); return }
    if (Number(f.residual_value || 0) > Number(f.cost)) { setError('The residual value cannot be more than the cost.'); return }
    if (!(Number(f.useful_life_months) >= 1)) { setError('Enter the useful life in months.'); return }
    setError(null)
    mutation.mutate()
  }

  return (
    <Modal title={asset ? 'Edit asset' : 'Add asset'} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <div className="grid grid-cols-2 gap-3">
          <div>
            <label htmlFor="as-code" className={label}>Asset code</label>
            <input id="as-code" maxLength={30} placeholder="e.g. PC-01" value={f.code} onChange={e => set({ code: e.target.value })} className={input} />
          </div>
          <div>
            <label htmlFor="as-kind" className={label}>Kind</label>
            <select id="as-kind" value={f.kind} onChange={e => set({ kind: e.target.value as AssetKind })} className={input}>
              {(Object.keys(ASSET_KIND_LABELS) as AssetKind[]).map(k => <option key={k} value={k}>{ASSET_KIND_LABELS[k]}</option>)}
            </select>
          </div>
        </div>
        <div>
          <label htmlFor="as-name" className={label}>Name</label>
          <input id="as-name" maxLength={100} placeholder="e.g. Canon IR 2520" value={f.name} onChange={e => set({ name: e.target.value })} className={input} />
        </div>
        <div className="grid grid-cols-2 gap-3">
          <div>
            <label htmlFor="as-location" className={label}>Shop</label>
            <select id="as-location" value={f.location_id} onChange={e => set({ location_id: e.target.value })} className={input}>
              <option value="">Select…</option>
              {(locations ?? []).filter(l => l.is_active).map(l => <option key={l.id} value={l.id}>{l.name}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="as-serial" className={label}>Serial number</label>
            <input id="as-serial" maxLength={60} value={f.serial_number} onChange={e => set({ serial_number: e.target.value })} className={input} />
          </div>
        </div>
        <div className="grid grid-cols-3 gap-3">
          <div>
            <label htmlFor="as-date" className={label}>Purchased</label>
            <input id="as-date" type="date" max={todayIso()} value={f.purchase_date} onChange={e => set({ purchase_date: e.target.value })} className={input} />
          </div>
          <div>
            <label htmlFor="as-cost" className={label}>Cost (TZS)</label>
            <input id="as-cost" type="number" min={0} value={f.cost} onChange={e => set({ cost: e.target.value })} className={input} />
          </div>
          <div>
            <label htmlFor="as-residual" className={label}>Residual (TZS)</label>
            <input id="as-residual" type="number" min={0} value={f.residual_value} onChange={e => set({ residual_value: e.target.value })} className={input} />
          </div>
        </div>
        <div className="grid grid-cols-3 gap-3">
          <div>
            <label htmlFor="as-life" className={label}>Life (months)</label>
            <input id="as-life" type="number" min={1} max={600} value={f.useful_life_months} onChange={e => set({ useful_life_months: e.target.value })} className={input} />
          </div>
          <div>
            <label htmlFor="as-warranty" className={label}>Warranty to</label>
            <input id="as-warranty" type="date" value={f.warranty_expires_on} onChange={e => set({ warranty_expires_on: e.target.value })} className={input} />
          </div>
          <div>
            <label htmlFor="as-status" className={label}>Status</label>
            <select id="as-status" value={f.status} onChange={e => set({ status: e.target.value as AssetStatus })} className={input}>
              {(Object.keys(ASSET_STATUS_LABELS) as AssetStatus[]).map(s => <option key={s} value={s}>{ASSET_STATUS_LABELS[s]}</option>)}
            </select>
          </div>
        </div>
        {printer && (
          <fieldset className="flex gap-6 rounded-md border border-gray-200 p-3 text-sm text-gray-700">
            <legend className="px-1 text-sm font-medium text-gray-700">Counters</legend>
            <label className="flex items-center gap-2"><input type="checkbox" checked={f.has_bw_counter} onChange={e => set({ has_bw_counter: e.target.checked })} className="h-4 w-4 rounded border-gray-300 text-primary-600" /> Black &amp; white</label>
            <label className="flex items-center gap-2"><input type="checkbox" checked={f.has_colour_counter} onChange={e => set({ has_colour_counter: e.target.checked })} className="h-4 w-4 rounded border-gray-300 text-primary-600" /> Colour</label>
          </fieldset>
        )}
        <div>
          <label htmlFor="as-notes" className={label}>Notes</label>
          <textarea id="as-notes" rows={2} maxLength={1000} value={f.notes} onChange={e => set({ notes: e.target.value })} className="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
        {error && <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
        <div className="flex justify-end gap-3">
          <button type="button" onClick={onClose} className="h-10 px-4 text-sm text-gray-600 hover:text-gray-800">Cancel</button>
          <button type="submit" disabled={mutation.isPending} className="h-10 rounded-md bg-primary-600 px-4 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
            {mutation.isPending ? 'Saving…' : asset ? 'Save changes' : 'Add asset'}
          </button>
        </div>
      </form>
    </Modal>
  )
}

/** An asset's maintenance log, with a form to add an entry. */
function MaintenancePanel({ asset, onClose }: { asset: Asset; onClose: () => void }) {
  const qc = useQueryClient()
  const { data } = useQuery({ queryKey: ['assets', asset.id], queryFn: () => assetsApi.show(asset.id).then(r => r.data.data) })
  const [f, setF] = useState({ maintenance_date: todayIso(), kind: 'service' as MaintenanceKind, description: '', cost: '', next_due_on: '' })
  const [error, setError] = useState<string | null>(null)
  const set = (patch: Partial<typeof f>) => setF(prev => ({ ...prev, ...patch }))

  const mutation = useMutation({
    mutationFn: () => assetsApi.addMaintenance(asset.id, {
      maintenance_date: f.maintenance_date, kind: f.kind, description: f.description.trim(),
      cost: f.cost === '' ? undefined : Number(f.cost), next_due_on: f.next_due_on || undefined,
    }),
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['assets'] })
      void qc.invalidateQueries({ queryKey: ['dashboard'] })
      setF({ maintenance_date: todayIso(), kind: 'service', description: '', cost: '', next_due_on: '' })
      setError(null)
    },
    onError: (err) => setError(apiErrorMessage(err, 'Could not record the maintenance.')),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    if (!f.description.trim()) { setError('Describe what was done.'); return }
    setError(null)
    mutation.mutate()
  }

  return (
    <Modal title={`Maintenance — ${asset.code}`} onClose={onClose}>
      <form onSubmit={submit} className="space-y-3 rounded-md border border-gray-200 p-3">
        <div className="grid grid-cols-2 gap-3">
          <div>
            <label htmlFor="mt-date" className={label}>Date</label>
            <input id="mt-date" type="date" max={todayIso()} value={f.maintenance_date} onChange={e => set({ maintenance_date: e.target.value })} className={input} />
          </div>
          <div>
            <label htmlFor="mt-kind" className={label}>Kind</label>
            <select id="mt-kind" value={f.kind} onChange={e => set({ kind: e.target.value as MaintenanceKind })} className={input}>
              {(Object.keys(MAINTENANCE_KIND_LABELS) as MaintenanceKind[]).map(k => <option key={k} value={k}>{MAINTENANCE_KIND_LABELS[k]}</option>)}
            </select>
          </div>
        </div>
        <div>
          <label htmlFor="mt-desc" className={label}>What was done</label>
          <input id="mt-desc" maxLength={255} value={f.description} onChange={e => set({ description: e.target.value })} className={input} />
        </div>
        <div className="grid grid-cols-2 gap-3">
          <div>
            <label htmlFor="mt-cost" className={label}>Cost (TZS)</label>
            <input id="mt-cost" type="number" min={0} value={f.cost} onChange={e => set({ cost: e.target.value })} className={input} />
          </div>
          <div>
            <label htmlFor="mt-next" className={label}>Next due</label>
            <input id="mt-next" type="date" value={f.next_due_on} onChange={e => set({ next_due_on: e.target.value })} className={input} />
          </div>
        </div>
        <p className="text-xs text-gray-500">A cost is also recorded as a Maintenance expense at {asset.location_name ?? 'the asset\'s shop'}.</p>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end">
          <button type="submit" disabled={mutation.isPending} className="h-9 rounded-md bg-primary-600 px-4 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
            {mutation.isPending ? 'Saving…' : 'Record maintenance'}
          </button>
        </div>
      </form>

      <div>
        <h3 className="text-sm font-semibold text-gray-700">History</h3>
        {(data?.maintenance ?? []).length === 0 ? (
          <p className="mt-2 text-sm text-gray-400">No maintenance recorded yet.</p>
        ) : (
          <ul className="mt-2 divide-y divide-gray-100 text-sm">
            {data!.maintenance.map(m => (
              <li key={m.id} className="py-2">
                <div className="flex justify-between">
                  <span className="font-medium text-gray-800">{m.maintenance_date} · {m.kind_label}</span>
                  {Number(m.cost) > 0 && <span className="text-gray-700">{tzs(m.cost)}</span>}
                </div>
                <p className="text-gray-600">{m.description}</p>
                <p className="text-xs text-gray-400">{m.recorded_by_name}{m.next_due_on ? ` · next due ${m.next_due_on}` : ''}</p>
              </li>
            ))}
          </ul>
        )}
      </div>
    </Modal>
  )
}

/** Stationery equipment register: assets, book value, maintenance. */
export default function EquipmentPage() {
  const [editing, setEditing] = useState<Asset | null | 'new'>(null)
  const [servicing, setServicing] = useState<Asset | null>(null)
  const { data: assets, isLoading } = useQuery({ queryKey: ['assets'], queryFn: () => assetsApi.list().then(r => r.data.data) })

  const active = (assets ?? []).filter(a => a.status !== 'retired')
  const totalValue = active.reduce((sum, a) => sum + Number(a.book_value), 0)

  const columns = [
    { key: 'code', header: 'Code' },
    { key: 'name', header: 'Asset', render: (a: Asset) => <span>{a.name}<span className="block text-xs text-gray-400">{a.kind_label}{a.location_name ? ` · ${a.location_name}` : ''}</span></span> },
    { key: 'cost', header: 'Cost', render: (a: Asset) => tzs(a.cost) },
    { key: 'book_value', header: 'Book value', render: (a: Asset) => tzs(a.book_value) },
    {
      key: 'status', header: 'Status',
      render: (a: Asset) => <Badge variant={a.status === 'in_use' ? 'success' : a.status === 'under_repair' ? 'warning' : 'default'}>{ASSET_STATUS_LABELS[a.status]}</Badge>,
    },
    {
      key: 'next_due_on', header: 'Next maintenance',
      render: (a: Asset) => a.next_due_on
        ? <span className={a.maintenance_due ? 'font-medium text-red-600' : 'text-gray-600'}>{a.next_due_on}{a.maintenance_due ? ' (due)' : ''}</span>
        : <span className="text-xs text-gray-400">—</span>,
    },
    {
      key: 'actions', header: '',
      render: (a: Asset) => (
        <div className="flex items-center gap-3">
          <button onClick={() => setServicing(a)} aria-label={`Maintenance for ${a.code}`} className="flex items-center gap-1 text-xs text-primary-600 hover:underline"><Wrench size={12} /> Maintenance</button>
          <button onClick={() => setEditing(a)} aria-label={`Edit ${a.code}`} className="flex items-center gap-1 text-xs text-primary-600 hover:underline"><Pencil size={12} /> Edit</button>
        </div>
      ),
    },
  ]

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-gray-900">Equipment</h1>
          <p className="text-sm text-gray-500">Book value of equipment in use: <span className="font-semibold text-gray-900">{tzs(totalValue)}</span></p>
        </div>
        <button onClick={() => setEditing('new')} className="flex h-9 items-center gap-2 rounded-md bg-primary-600 px-4 text-sm font-medium text-white hover:bg-primary-700">
          <Plus size={16} /> Add asset
        </button>
      </div>
      <DataTable columns={columns} data={assets ?? []} isLoading={isLoading} emptyMessage="No equipment yet. Add your photocopiers, printers and other machines." />
      {editing !== null && <AssetForm asset={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
      {servicing && <MaintenancePanel asset={servicing} onClose={() => setServicing(null)} />}
    </div>
  )
}
