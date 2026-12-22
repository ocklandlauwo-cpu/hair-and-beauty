import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Trash2, X } from 'lucide-react'
import { clientPricesApi } from '@/api/clientPrices'
import { productsApi } from '@/api/products'
import { servicesApi } from '@/api/services'
import { usePermissions } from '@/hooks/usePermissions'
import { apiErrorMessage } from '@/lib/utils'

const field = 'mt-1 block h-9 w-full rounded-md border border-gray-300 px-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'

/**
 * A client's agreed prices (stationery P2-5). Service prices need services.manage; product prices
 * (per single unit; a pack is that × its size) need products.set_prices. The lowest price applies.
 */
export default function ClientPricesModal({ clientId, clientName, onClose }: { clientId: number; clientName: string; onClose: () => void }) {
  const qc = useQueryClient()
  const { can } = usePermissions()
  const canServices = can('services.manage')
  const canProducts = can('products.set_prices')
  const [kind, setKind] = useState<'service' | 'product'>(canServices ? 'service' : 'product')
  const [itemId, setItemId] = useState<number | ''>('')
  const [price, setPrice] = useState('')
  const [error, setError] = useState<string | null>(null)

  const { data: prices } = useQuery({ queryKey: ['client-prices', clientId], queryFn: () => clientPricesApi.list(clientId).then(r => r.data.data) })
  const { data: services } = useQuery({ queryKey: ['services'], queryFn: () => servicesApi.list().then(r => r.data.data), enabled: canServices })
  const { data: products } = useQuery({ queryKey: ['products', 'all-for-prices'], queryFn: () => productsApi.list({ per_page: 500 }).then(r => r.data.data), enabled: canProducts })
  const refresh = () => void qc.invalidateQueries({ queryKey: ['client-prices', clientId] })

  const save = useMutation({
    mutationFn: () => clientPricesApi.set(clientId, { ...(kind === 'service' ? { service_id: Number(itemId) } : { product_id: Number(itemId) }), price: Number(price) }),
    onSuccess: () => { setItemId(''); setPrice(''); setError(null); refresh() },
    onError: (err) => setError(apiErrorMessage(err, 'Could not save the price.')),
  })
  const remove = useMutation({
    mutationFn: (id: number) => clientPricesApi.remove(clientId, id),
    onSuccess: () => { setError(null); refresh() },
    onError: (err) => setError(apiErrorMessage(err, 'Could not remove the price.')),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    if (itemId === '') { setError(`Choose the ${kind}.`); return }
    if (price === '' || !(Number(price) >= 0)) { setError('Enter the agreed price.'); return }
    save.mutate()
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40" role="dialog" aria-modal="true" aria-label={`Prices for ${clientName}`}>
      <div className="max-h-[90vh] w-full max-w-lg space-y-4 overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div className="flex items-center justify-between">
          <h2 className="text-base font-semibold text-gray-900">Agreed prices — {clientName}</h2>
          <button type="button" onClick={onClose} aria-label="Close dialog" className="text-gray-400 hover:text-gray-600"><X size={18} /></button>
        </div>
        <p className="text-xs text-gray-500">Used when this customer is chosen on a sale or an order. If a bulk price is lower, the bulk price is used.</p>

        {(prices ?? []).length === 0 ? <p className="text-sm text-gray-400">No agreed prices yet.</p> : (
          <ul className="divide-y divide-gray-100 text-sm" aria-label="Agreed prices">
            {prices!.map(p => (
              <li key={p.id} className="flex items-center justify-between py-1.5">
                <span>{p.name} <span className="text-xs text-gray-400">({p.kind === 'product' ? `per ${p.unit ?? 'unit'}` : `per ${p.unit}`}{p.standard_price ? `, normally ${Number(p.standard_price).toLocaleString('en-US')}` : ''})</span></span>
                <span className="flex items-center gap-3">
                  <span className="font-medium">{Number(p.price).toLocaleString('en-US')}</span>
                  {((p.kind === 'service' && canServices) || (p.kind === 'product' && canProducts)) && (
                    <button type="button" onClick={() => remove.mutate(p.id)} aria-label={`Remove price for ${p.name}`} className="text-gray-300 hover:text-red-500"><Trash2 size={14} /></button>
                  )}
                </span>
              </li>
            ))}
          </ul>
        )}

        {(canServices || canProducts) && (
          <form onSubmit={submit} className="grid grid-cols-6 items-end gap-2 rounded-md border border-gray-200 p-3">
            <div className="col-span-2">
              <label htmlFor="cp-kind" className="text-xs text-gray-500">For</label>
              <select id="cp-kind" value={kind} onChange={e => { setKind(e.target.value as 'service' | 'product'); setItemId('') }} className={field}>
                {canServices && <option value="service">A service</option>}
                {canProducts && <option value="product">A product</option>}
              </select>
            </div>
            <div className="col-span-2">
              <label htmlFor="cp-item" className="text-xs text-gray-500">{kind === 'service' ? 'Service' : 'Product'}</label>
              <select id="cp-item" value={itemId} onChange={e => setItemId(e.target.value === '' ? '' : Number(e.target.value))} className={field}>
                <option value="">Select…</option>
                {(kind === 'service' ? services ?? [] : products ?? []).map(x => <option key={x.id} value={x.id}>{x.name}</option>)}
              </select>
            </div>
            <div>
              <label htmlFor="cp-price" className="text-xs text-gray-500">Price</label>
              <input id="cp-price" type="number" min={0} value={price} onChange={e => setPrice(e.target.value)} className={field} />
            </div>
            <button type="submit" disabled={save.isPending} className="h-9 rounded-md bg-primary-600 px-3 text-sm font-medium text-white disabled:opacity-50">Save</button>
          </form>
        )}
        {error && <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
      </div>
    </div>
  )
}
