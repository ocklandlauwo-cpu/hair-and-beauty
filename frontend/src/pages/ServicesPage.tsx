import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Pencil, Plus, Trash2, X } from 'lucide-react'
import {
  servicesApi, ACTIVITY_LABELS, CHARGE_UNITS,
  type ChargeUnit, type MachineCounter, type Service, type ServiceActivity, type ServiceActivityRow,
} from '@/api/services'
import { productsApi } from '@/api/products'
import { assetsApi } from '@/api/assets'
import { usePermissions } from '@/hooks/usePermissions'
import DataTable from '@/components/ui/DataTable'
import Badge from '@/components/ui/Badge'
import { apiErrorMessage } from '@/lib/utils'

const input = 'mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'

interface MaterialRow { product_id: number | ''; quantity: string; per_sheet: boolean }

/** Add or edit a service with its recipe: the products it uses per charged unit. */
function ServiceModal({ service, onClose }: { service: Service | null; onClose: () => void }) {
  const qc = useQueryClient()
  const [name, setName] = useState(service?.name ?? '')
  const [activity, setActivity] = useState<ServiceActivity>(service?.activity ?? 'printing')
  const [chargeUnit, setChargeUnit] = useState<ChargeUnit>(service?.charge_unit ?? 'page')
  const [price, setPrice] = useState(service ? String(Number(service.price)) : '')
  const [isActive, setIsActive] = useState(service?.is_active ?? true)
  // P2-2: the machine counter this service's units click (needs equipment.manage to list machines).
  const canLinkMachine = usePermissions().can('equipment.manage')
  const [assetId, setAssetId] = useState<number | ''>(service?.asset_id ?? '')
  const [counter, setCounter] = useState<MachineCounter | ''>(service?.counter ?? '')
  const [clicks, setClicks] = useState(String(service?.clicks_per_unit ?? 1))
  // P2-5: bulk prices from a quantity up (the price above is for 1+).
  const [tiers, setTiers] = useState<Array<{ min_quantity: string; price: string }>>(
    (service?.tiers ?? []).map(t => ({ min_quantity: String(t.min_quantity), price: String(Number(t.price)) })),
  )
  const { data: machines } = useQuery({
    queryKey: ['assets'],
    queryFn: () => assetsApi.list().then(r => r.data.data),
    enabled: canLinkMachine,
    select: list => list.filter(a => a.status !== 'retired' && (a.has_bw_counter || a.has_colour_counter)),
  })
  const machine = machines?.find(m => m.id === assetId)
  const machineCounters = machine ? ([machine.has_bw_counter && 'bw', machine.has_colour_counter && 'colour'].filter(Boolean) as MachineCounter[]) : []
  const [materials, setMaterials] = useState<MaterialRow[]>(
    service?.materials.map(m => ({ product_id: m.product_id, quantity: String(Number(m.quantity)), per_sheet: m.per_sheet })) ?? [],
  )
  const [error, setError] = useState<string | null>(null)

  const { data: products } = useQuery({
    queryKey: ['products', 'all-for-recipes'],
    queryFn: () => productsApi.list({ per_page: 500 }).then(r => r.data.data),
  })

  const mutation = useMutation({
    mutationFn: () => {
      const payload = {
        name: name.trim(), activity, charge_unit: chargeUnit, price: Number(price), is_active: isActive,
        materials: materials.map(m => ({ product_id: Number(m.product_id), quantity: Number(m.quantity), per_sheet: m.per_sheet })),
        ...(canLinkMachine ? {
          asset_id: assetId === '' ? null : assetId,
          counter: assetId === '' ? null : (counter || null),
          clicks_per_unit: Number(clicks) || 1,
        } : {}),
        tiers: tiers.map(t => ({ min_quantity: Number(t.min_quantity), price: Number(t.price) })),
      }
      return service ? servicesApi.update(service.id, payload) : servicesApi.create(payload)
    },
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['services'] })
      onClose()
    },
    onError: (err) => setError(apiErrorMessage(err, 'Could not save the service.')),
  })

  const setRow = (idx: number, patch: Partial<MaterialRow>) => setMaterials(rows => rows.map((r, j) => j === idx ? { ...r, ...patch } : r))

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    if (!name.trim()) { setError('Enter the service name.'); return }
    if (price === '' || isNaN(Number(price)) || Number(price) < 0) { setError('Enter a valid price.'); return }
    if (materials.some(m => m.product_id === '' || !(Number(m.quantity) > 0))) { setError('Choose a product and a quantity for every material.'); return }
    if (new Set(materials.map(m => m.product_id)).size !== materials.length) { setError('Each product can be listed once.'); return }
    if (assetId !== '' && !counter) { setError('Choose the counter this service uses on the machine.'); return }
    if (tiers.some(t => !(Number.isInteger(Number(t.min_quantity)) && Number(t.min_quantity) >= 2) || t.price === '' || !(Number(t.price) >= 0))) {
      setError('Each bulk price needs a quantity of 2 or more and a price.'); return
    }
    if (new Set(tiers.map(t => Number(t.min_quantity))).size !== tiers.length) { setError('Each bulk quantity can be listed once.'); return }
    setError(null)
    mutation.mutate()
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40" role="dialog" aria-modal="true" aria-label={service ? 'Edit service' : 'Add service'}>
      <form onSubmit={submit} className="max-h-[90vh] w-full max-w-lg space-y-4 overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div className="flex items-center justify-between">
          <h2 className="text-base font-semibold text-gray-900">{service ? 'Edit service' : 'Add service'}</h2>
          <button type="button" onClick={onClose} aria-label="Close dialog" className="text-gray-400 hover:text-gray-600"><X size={18} /></button>
        </div>

        <div>
          <label htmlFor="sv-name" className="block text-sm font-medium text-gray-700">Name</label>
          <input id="sv-name" type="text" maxLength={100} placeholder="e.g. Print A4 colour" value={name} onChange={e => setName(e.target.value)} className={input} />
        </div>
        <div className="grid grid-cols-3 gap-3">
          <div>
            <label htmlFor="sv-activity" className="block text-sm font-medium text-gray-700">Activity</label>
            <select id="sv-activity" value={activity} onChange={e => setActivity(e.target.value as ServiceActivity)} className={input}>
              {(Object.keys(ACTIVITY_LABELS) as ServiceActivity[]).map(a => <option key={a} value={a}>{ACTIVITY_LABELS[a]}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="sv-unit" className="block text-sm font-medium text-gray-700">Charged per</label>
            <select id="sv-unit" value={chargeUnit} onChange={e => setChargeUnit(e.target.value as ChargeUnit)} className={input}>
              {CHARGE_UNITS.map(u => <option key={u} value={u}>{u}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="sv-price" className="block text-sm font-medium text-gray-700">Price (TZS)</label>
            <input id="sv-price" type="number" min={0} value={price} onChange={e => setPrice(e.target.value)} className={input} />
          </div>
        </div>

        <fieldset className="space-y-2 rounded-md border border-gray-200 p-3">
          <legend className="px-1 text-sm font-medium text-gray-700">Materials used per {chargeUnit}</legend>
          <p className="text-xs text-gray-500">Taken from the shop's stock at each sale. Tick <em>per sheet</em> for paper, so a duplex job uses one sheet for two sides. Leave empty for services that use nothing (scanning, typing).</p>
          {materials.map((m, idx) => (
            <div key={idx} className="flex items-end gap-2">
              <div className="flex-1">
                <label htmlFor={`sv-mat-${idx}`} className="block text-xs text-gray-600">Product</label>
                <select id={`sv-mat-${idx}`} value={m.product_id} onChange={e => setRow(idx, { product_id: e.target.value === '' ? '' : Number(e.target.value) })} className={input}>
                  <option value="">Select…</option>
                  {(products ?? []).map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
                </select>
              </div>
              <div className="w-20">
                <label htmlFor={`sv-qty-${idx}`} className="block text-xs text-gray-600">Qty</label>
                <input id={`sv-qty-${idx}`} type="number" min={0} step="any" value={m.quantity} onChange={e => setRow(idx, { quantity: e.target.value })} className={input} />
              </div>
              <label className="flex h-10 items-center gap-1 text-xs text-gray-700">
                <input type="checkbox" checked={m.per_sheet} onChange={e => setRow(idx, { per_sheet: e.target.checked })} className="h-4 w-4 rounded border-gray-300 text-primary-600" />
                per sheet
              </label>
              <button type="button" onClick={() => setMaterials(rows => rows.filter((_, j) => j !== idx))} aria-label={`Remove material ${idx + 1}`} className="h-10 text-gray-300 hover:text-red-500">
                <Trash2 size={14} />
              </button>
            </div>
          ))}
          <button type="button" onClick={() => setMaterials(rows => [...rows, { product_id: '', quantity: '1', per_sheet: false }])}
            className="flex items-center gap-1 text-xs font-medium text-primary-700 hover:underline">
            <Plus size={12} /> Add material
          </button>
        </fieldset>

        <fieldset className="space-y-2 rounded-md border border-gray-200 p-3">
          <legend className="px-1 text-sm font-medium text-gray-700">Bulk prices (optional)</legend>
          <p className="text-xs text-gray-500">A lower price from a quantity up, e.g. 100+ {chargeUnit}s at 150. A customer's own price applies instead when it is lower.</p>
          {tiers.map((t, idx) => (
            <div key={idx} className="flex items-end gap-2">
              <div className="w-28">
                <label htmlFor={`sv-tier-qty-${idx}`} className="block text-xs text-gray-600">From qty</label>
                <input id={`sv-tier-qty-${idx}`} type="number" min={2} step={1} value={t.min_quantity}
                  onChange={e => setTiers(ts => ts.map((x, j) => j === idx ? { ...x, min_quantity: e.target.value } : x))} className={input} />
              </div>
              <div className="w-32">
                <label htmlFor={`sv-tier-price-${idx}`} className="block text-xs text-gray-600">Price (TZS)</label>
                <input id={`sv-tier-price-${idx}`} type="number" min={0} value={t.price}
                  onChange={e => setTiers(ts => ts.map((x, j) => j === idx ? { ...x, price: e.target.value } : x))} className={input} />
              </div>
              <button type="button" onClick={() => setTiers(ts => ts.filter((_, j) => j !== idx))} aria-label={`Remove bulk price ${idx + 1}`} className="h-10 text-gray-300 hover:text-red-500">
                <Trash2 size={14} />
              </button>
            </div>
          ))}
          <button type="button" onClick={() => setTiers(ts => [...ts, { min_quantity: '', price: '' }])}
            className="flex items-center gap-1 text-xs font-medium text-primary-700 hover:underline">
            <Plus size={12} /> Add bulk price
          </button>
        </fieldset>

        {canLinkMachine && (machines ?? []).length > 0 && (
          <fieldset className="grid grid-cols-3 gap-3 rounded-md border border-gray-200 p-3">
            <legend className="px-1 text-sm font-medium text-gray-700">Machine counter (optional)</legend>
            <div>
              <label htmlFor="sv-machine" className="block text-xs text-gray-600">Machine</label>
              <select id="sv-machine" value={assetId} onChange={e => {
                const id = e.target.value === '' ? '' : Number(e.target.value)
                setAssetId(id)
                const m = machines?.find(x => x.id === id)
                setCounter(m ? (m.has_bw_counter ? 'bw' : 'colour') : '')
              }} className={input}>
                <option value="">None</option>
                {(machines ?? []).map(m => <option key={m.id} value={m.id}>{m.code} · {m.name}</option>)}
              </select>
            </div>
            <div>
              <label htmlFor="sv-counter" className="block text-xs text-gray-600">Counter</label>
              <select id="sv-counter" value={counter} disabled={assetId === ''} onChange={e => setCounter(e.target.value as MachineCounter)} className={input}>
                {assetId === '' && <option value="">—</option>}
                {machineCounters.map(c => <option key={c} value={c}>{c === 'bw' ? 'Black & white' : 'Colour'}</option>)}
              </select>
            </div>
            <div>
              <label htmlFor="sv-clicks" className="block text-xs text-gray-600">Clicks per {chargeUnit}</label>
              <input id="sv-clicks" type="number" min={1} max={1000} disabled={assetId === ''} value={clicks} onChange={e => setClicks(e.target.value)} className={input} />
            </div>
          </fieldset>
        )}

        <label className="flex items-center gap-2 text-sm text-gray-700">
          <input type="checkbox" checked={isActive} onChange={e => setIsActive(e.target.checked)} className="h-4 w-4 rounded border-gray-300 text-primary-600" />
          Active (can be sold)
        </label>

        {error && <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}

        <div className="flex justify-end gap-3">
          <button type="button" onClick={onClose} className="h-10 px-4 text-sm text-gray-600 hover:text-gray-800">Cancel</button>
          <button type="submit" disabled={mutation.isPending} className="h-10 rounded-md bg-primary-600 px-4 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
            {mutation.isPending ? 'Saving…' : service ? 'Save changes' : 'Add service'}
          </button>
        </div>
      </form>
    </div>
  )
}

/** Stationery services, their prices and recipes, and which activities are on. */
export default function ServicesPage() {
  const qc = useQueryClient()
  const [editing, setEditing] = useState<Service | null | 'new'>(null)
  const [activityError, setActivityError] = useState<string | null>(null)

  const { data: services, isLoading } = useQuery({
    queryKey: ['services'],
    queryFn: () => servicesApi.list().then(r => r.data.data),
  })
  const { data: activities } = useQuery({
    queryKey: ['services', 'activities'],
    queryFn: () => servicesApi.activities().then(r => r.data.data),
  })

  const toggle = useMutation({
    mutationFn: (row: ServiceActivityRow) => {
      const off = (activities ?? []).filter(a => (a.code === row.code ? row.is_on : !a.is_on)).map(a => a.code)
      return servicesApi.setActivitiesOff(off)
    },
    onSuccess: (res) => {
      qc.setQueryData(['services', 'activities'], res.data.data)
      void qc.invalidateQueries({ queryKey: ['services'] })
      setActivityError(null)
    },
    onError: (err) => setActivityError(apiErrorMessage(err, 'Could not change the activity.')),
  })

  const columns = [
    { key: 'name', header: 'Service' },
    {
      key: 'activity', header: 'Activity',
      render: (s: Service) => <span>{s.activity_label}{!s.activity_on && <span className="ml-1 text-xs text-gray-400">(off)</span>}</span>,
    },
    {
      key: 'price', header: 'Price',
      render: (s: Service) => (
        <span>
          {Number(s.price).toLocaleString('en-US')} / {s.charge_unit}
          {(s.tiers ?? []).length > 0 && (
            <span className="block text-xs text-gray-500">{s.tiers!.map(t => `${t.min_quantity}+ at ${Number(t.price).toLocaleString('en-US')}`).join(', ')}</span>
          )}
        </span>
      ),
    },
    {
      key: 'materials', header: 'Materials',
      render: (s: Service) => s.materials.length === 0
        ? <span className="text-xs text-gray-400">None</span>
        : <span className="text-xs text-gray-600">{s.materials.map(m => `${Number(m.quantity)} × ${m.product_name}${m.per_sheet ? ' (per sheet)' : ''}`).join(', ')}</span>,
    },
    { key: 'is_active', header: 'Status', render: (s: Service) => <Badge variant={s.is_active ? 'success' : 'default'}>{s.is_active ? 'Active' : 'Inactive'}</Badge> },
    {
      key: 'actions', header: '',
      render: (s: Service) => (
        <button onClick={() => setEditing(s)} aria-label={`Edit ${s.name}`} className="flex items-center gap-1 text-xs text-primary-600 hover:underline">
          <Pencil size={12} /> Edit
        </button>
      ),
    },
  ]

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <h1 className="text-xl font-semibold text-gray-900">Services</h1>
        <button onClick={() => setEditing('new')} className="flex h-9 items-center gap-2 rounded-md bg-primary-600 px-4 text-sm font-medium text-white hover:bg-primary-700">
          <Plus size={16} /> Add service
        </button>
      </div>

      <section className="rounded-lg border border-gray-200 bg-white p-4">
        <h2 className="text-sm font-semibold text-gray-900">Activities</h2>
        <p className="text-xs text-gray-500">An activity that is off hides its services from sales.</p>
        <div className="mt-3 flex flex-wrap gap-2">
          {(activities ?? []).map(a => (
            <label key={a.code} className="flex items-center gap-2 rounded-full border border-gray-200 px-3 py-1 text-xs text-gray-700">
              <input type="checkbox" checked={a.is_on} disabled={toggle.isPending} onChange={() => toggle.mutate(a)} className="h-3.5 w-3.5 rounded border-gray-300 text-primary-600" />
              {a.label}{a.services > 0 && <span className="text-gray-400">({a.services})</span>}
            </label>
          ))}
        </div>
        {activityError && <p role="alert" className="mt-2 text-xs text-red-600">{activityError}</p>}
      </section>

      <DataTable columns={columns} data={services ?? []} isLoading={isLoading} emptyMessage="No services yet. Add your first one, e.g. Print A4 B/W." />

      {editing !== null && <ServiceModal service={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
    </div>
  )
}
