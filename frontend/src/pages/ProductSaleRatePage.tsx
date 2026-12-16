import { useMemo, useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { Percent } from 'lucide-react'
import { reportsApi } from '@/api/reports'
import { locationsApi } from '@/api/locations'
import { formatQty } from '@/lib/quantity'

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const today = new Date()
const defaultFrom = iso(new Date(today.getFullYear(), today.getMonth(), 1))
const defaultTo = iso(today)

const tzs = (v: string | number) => `TZS ${Number(v).toLocaleString('en-US', { maximumFractionDigits: 0 })}`
const pct = (v: number) => `${v.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}%`

/** A percentage with a thin bar, so the leaders stand out at a glance. */
function PctBar({ value, tone }: { value: number; tone: 'units' | 'revenue' }) {
  return (
    <div className="flex items-center justify-end gap-2">
      <div className="hidden h-1.5 w-20 overflow-hidden rounded-full bg-gray-100 sm:block" aria-hidden="true">
        <div className={`h-full rounded-full ${tone === 'units' ? 'bg-primary-500' : 'bg-green-600'}`} style={{ width: `${Math.min(value, 100)}%` }} />
      </div>
      <span className="w-16 text-right tabular-nums">{pct(value)}</span>
    </div>
  )
}

/** Each product's share of units sold and of revenue, by date range and shop. */
export default function ProductSaleRatePage() {
  const [from, setFrom] = useState(defaultFrom)
  const [to, setTo] = useState(defaultTo)
  const [shop, setShop] = useState<number | ''>('')
  const [search, setSearch] = useState('')

  const { data: locations } = useQuery({
    queryKey: ['locations'],
    queryFn: () => locationsApi.list().then(r => r.data.data),
  })
  const shops = (locations ?? []).filter(l => l.type === 'shop')

  const rangeOk = !!from && !!to && from <= to
  const { data, isLoading, isError } = useQuery({
    queryKey: ['reports', 'product-sale-rate', from, to, shop],
    queryFn: () => reportsApi.productSaleRate({ from, to, ...(shop === '' ? {} : { location_id: shop }) }).then(r => r.data),
    enabled: rangeOk,
    placeholderData: keepPreviousData,
  })

  const rows = useMemo(() => {
    const all = data?.data ?? []
    const q = search.trim().toLowerCase()
    return q ? all.filter(r => r.product_name.toLowerCase().includes(q) || (r.category_name ?? '').toLowerCase().includes(q)) : all
  }, [data, search])
  const meta = data?.meta

  return (
    <div className="space-y-4">
      <div>
        <h1 className="flex items-center gap-2 text-xl font-bold text-gray-900"><Percent size={20} /> Product Sale Rate</h1>
        <p className="mt-1 text-sm text-gray-500">Each product's share of units sold and of revenue. Reverted sales are left out.</p>
      </div>

      <div className="flex flex-wrap items-end gap-3 rounded-xl border border-warm-200 bg-white p-4">
        <div>
          <label htmlFor="sr-from" className="mb-1 block text-xs font-medium text-gray-500">From</label>
          <input id="sr-from" type="date" value={from} max={to || undefined} onChange={e => setFrom(e.target.value)}
            className="h-9 rounded-md border border-gray-300 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
        <div>
          <label htmlFor="sr-to" className="mb-1 block text-xs font-medium text-gray-500">To</label>
          <input id="sr-to" type="date" value={to} min={from || undefined} onChange={e => setTo(e.target.value)}
            className="h-9 rounded-md border border-gray-300 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
        <div>
          <label htmlFor="sr-shop" className="mb-1 block text-xs font-medium text-gray-500">Shop</label>
          <select id="sr-shop" value={shop} onChange={e => setShop(e.target.value === '' ? '' : Number(e.target.value))}
            className="h-9 rounded-md border border-gray-300 bg-white px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600">
            <option value="">All shops</option>
            {shops.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        </div>
        <div className="min-w-[12rem] flex-1">
          <label htmlFor="sr-search" className="mb-1 block text-xs font-medium text-gray-500">Find product</label>
          <input id="sr-search" type="search" value={search} onChange={e => setSearch(e.target.value)} placeholder="Product or category"
            className="h-9 w-full rounded-md border border-gray-300 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
      </div>

      {!rangeOk && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">Choose a From date on or before the To date.</p>}

      {meta && (
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
          <div className="rounded-xl border border-warm-200 bg-white p-4">
            <p className="text-xs text-gray-500">Revenue</p>
            <p className="mt-1 text-lg font-bold text-gray-900">{tzs(meta.total_revenue)}</p>
          </div>
          <div className="rounded-xl border border-warm-200 bg-white p-4">
            <p className="text-xs text-gray-500">Units sold</p>
            <p className="mt-1 text-lg font-bold text-gray-900">{Number(meta.total_units).toLocaleString('en-US', { maximumFractionDigits: 3 })}</p>
          </div>
          <div className="rounded-xl border border-warm-200 bg-white p-4">
            <p className="text-xs text-gray-500">Sales</p>
            <p className="mt-1 text-lg font-bold text-gray-900">{meta.sales_count.toLocaleString('en-US')}</p>
          </div>
          <div className="rounded-xl border border-warm-200 bg-white p-4">
            <p className="text-xs text-gray-500">Products sold</p>
            <p className="mt-1 text-lg font-bold text-gray-900">{meta.product_count.toLocaleString('en-US')}</p>
          </div>
        </div>
      )}

      <div className="overflow-x-auto rounded-xl border border-warm-200 bg-white">
        <table className="w-full text-sm">
          <thead className="bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-500">
            <tr>
              <th className="px-4 py-2 font-medium">#</th>
              <th className="px-4 py-2 font-medium">Product</th>
              <th className="px-4 py-2 font-medium">Category</th>
              <th className="px-4 py-2 text-right font-medium">Units sold</th>
              <th className="px-4 py-2 text-right font-medium">% of units</th>
              <th className="px-4 py-2 text-right font-medium">Revenue</th>
              <th className="px-4 py-2 text-right font-medium">% of revenue</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {rows.map((r, i) => (
              <tr key={r.product_id}>
                <td className="px-4 py-2 text-gray-400 tabular-nums">{i + 1}</td>
                <td className="px-4 py-2 font-medium text-gray-900">{r.product_name}</td>
                <td className="px-4 py-2 text-gray-600">{r.category_name ?? '—'}</td>
                <td className="whitespace-nowrap px-4 py-2 text-right tabular-nums">{formatQty(r.units_sold, r.measure ?? undefined)}</td>
                <td className="px-4 py-2 text-gray-700"><PctBar value={r.units_pct} tone="units" /></td>
                <td className="whitespace-nowrap px-4 py-2 text-right tabular-nums">{tzs(r.revenue)}</td>
                <td className="px-4 py-2 text-gray-700"><PctBar value={r.revenue_pct} tone="revenue" /></td>
              </tr>
            ))}
            {rangeOk && !isLoading && !isError && rows.length === 0 && (
              <tr><td colSpan={7} className="px-4 py-8 text-center text-gray-400">{search ? 'No product matches.' : 'No sales in this range.'}</td></tr>
            )}
            {isLoading && <tr><td colSpan={7} className="px-4 py-8 text-center text-gray-400">Loading…</td></tr>}
            {isError && <tr><td colSpan={7} className="px-4 py-8 text-center text-red-600">Could not load the report.</td></tr>}
          </tbody>
        </table>
      </div>
    </div>
  )
}
