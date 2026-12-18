import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { Layers } from 'lucide-react'
import { materialUseApi } from '@/api/services'
import { locationsApi } from '@/api/locations'

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const today = new Date()
const defaultFrom = iso(new Date(today.getFullYear(), today.getMonth(), 1))
const defaultTo = iso(today)

const tzs = (v: string | number) => `TZS ${Number(v).toLocaleString('en-US', { maximumFractionDigits: 0 })}`
const qty = (v: string, unit: string | null) => `${Number(v).toLocaleString('en-US', { maximumFractionDigits: 3 })}${unit ? ` ${unit}` : ''}`
const field = 'h-9 rounded-md border border-gray-300 bg-white px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'

/** Stationery: the materials each service took from stock in a period, and their cost. */
export default function MaterialUsePage() {
  const [from, setFrom] = useState(defaultFrom)
  const [to, setTo] = useState(defaultTo)
  const [shop, setShop] = useState<number | ''>('')

  const { data: locations } = useQuery({
    queryKey: ['locations'],
    queryFn: () => locationsApi.list().then(r => r.data.data),
  })
  const shops = (locations ?? []).filter(l => l.type === 'shop')

  const rangeOk = !!from && !!to && from <= to
  const { data, isLoading, isError } = useQuery({
    queryKey: ['reports', 'material-use', from, to, shop],
    queryFn: () => materialUseApi.get({ from, to, ...(shop === '' ? {} : { location_id: shop }) }).then(r => r.data.data),
    enabled: rangeOk,
    placeholderData: keepPreviousData,
  })

  return (
    <div className="space-y-4">
      <div>
        <h1 className="flex items-center gap-2 text-xl font-bold text-gray-900"><Layers size={20} /> Material Use</h1>
        <p className="mt-1 text-sm text-gray-500">What each service used from stock, at average cost. Reverted sales are left out.</p>
      </div>

      <div className="flex flex-wrap items-end gap-3 rounded-xl border border-warm-200 bg-white p-4">
        <div>
          <label htmlFor="mu-from" className="mb-1 block text-xs font-medium text-gray-500">From</label>
          <input id="mu-from" type="date" value={from} max={to || undefined} onChange={e => setFrom(e.target.value)} className={field} />
        </div>
        <div>
          <label htmlFor="mu-to" className="mb-1 block text-xs font-medium text-gray-500">To</label>
          <input id="mu-to" type="date" value={to} min={from || undefined} onChange={e => setTo(e.target.value)} className={field} />
        </div>
        <div>
          <label htmlFor="mu-shop" className="mb-1 block text-xs font-medium text-gray-500">Shop</label>
          <select id="mu-shop" value={shop} onChange={e => setShop(e.target.value === '' ? '' : Number(e.target.value))} className={field}>
            <option value="">All shops</option>
            {shops.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        </div>
        {data && <p className="ml-auto text-sm text-gray-600">Total material cost: <span className="font-semibold text-gray-900">{tzs(data.total_cost)}</span></p>}
      </div>

      {!rangeOk && <p className="text-sm text-red-600">Choose a start date on or before the end date.</p>}
      {isError && <p className="text-sm text-red-600">Could not load the report.</p>}
      {isLoading && <p className="text-sm text-gray-400">Loading…</p>}

      {data && (data.rows.length === 0 ? (
        <p className="rounded-xl border border-warm-200 bg-white p-6 text-center text-sm text-gray-400">No materials used in this period.</p>
      ) : (
        <div className="grid gap-4 lg:grid-cols-2">
          <section className="overflow-x-auto rounded-xl border border-warm-200 bg-white">
            <h2 className="px-4 pt-3 text-sm font-semibold text-gray-700">By service</h2>
            <table className="mt-2 w-full text-sm">
              <thead className="bg-gray-50 text-xs text-gray-500">
                <tr>
                  <th className="px-4 py-2 text-left font-medium">Service</th>
                  <th className="px-4 py-2 text-left font-medium">Material</th>
                  <th className="px-4 py-2 text-right font-medium">Used</th>
                  <th className="px-4 py-2 text-right font-medium">Cost</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100">
                {data.rows.map(r => (
                  <tr key={`${r.service_id}-${r.product_id}`}>
                    <td className="px-4 py-2 text-gray-800">{r.service_name}</td>
                    <td className="px-4 py-2 text-gray-600">{r.product_name}</td>
                    <td className="px-4 py-2 text-right tabular-nums">{qty(r.quantity, r.unit)}</td>
                    <td className="px-4 py-2 text-right tabular-nums">{tzs(r.cost)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </section>
          <section className="overflow-x-auto rounded-xl border border-warm-200 bg-white">
            <h2 className="px-4 pt-3 text-sm font-semibold text-gray-700">By material</h2>
            <table className="mt-2 w-full text-sm">
              <thead className="bg-gray-50 text-xs text-gray-500">
                <tr>
                  <th className="px-4 py-2 text-left font-medium">Material</th>
                  <th className="px-4 py-2 text-right font-medium">Used</th>
                  <th className="px-4 py-2 text-right font-medium">Cost</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100">
                {data.by_product.map(p => (
                  <tr key={p.product_id}>
                    <td className="px-4 py-2 text-gray-800">{p.product_name}</td>
                    <td className="px-4 py-2 text-right tabular-nums">{qty(p.quantity, p.unit)}</td>
                    <td className="px-4 py-2 text-right tabular-nums">{tzs(p.cost)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </section>
        </div>
      ))}
    </div>
  )
}
