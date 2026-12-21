import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { toast } from 'sonner'
import { purchasesApi, type CreatePurchasePayload } from '@/api/purchases'
import { productsApi, type Product } from '@/api/products'
import { suppliersApi } from '@/api/suppliers'
import { locationsApi, type Location } from '@/api/locations'
import { useAuth } from '@/contexts/AuthContext'
import { useEntitlements } from '@/hooks/useEntitlements'
import { usePermissions } from '@/hooks/usePermissions'
import { apiErrorMessage } from '@/lib/utils'
import { measureSuffix, qtyError, qtyInputProps, lineTotal } from '@/lib/quantity'

interface LineItem {
  product: Product
  /** As typed; checked against the product's measure on submit. */
  quantity: string
  unit_cost: number
  /** Stationery: bought by the pack (quantity in packs, cost per pack) or by the single unit. */
  buyUnit: 'base' | 'pack'
  expiry_date: string
  batch_number: string
}

/**
 * Where a purchase may be received (mirrors StorePurchaseRequest):
 * - the store: distribution module, admin or store keeper
 * - a shop: a role in direct_purchase_roles; a seller only their own shop
 */
export function receiveOptions(
  locations: Location[],
  role: string | undefined,
  ownLocationId: number | null | undefined,
  canStore: boolean,
  canShop: boolean,
): Location[] {
  const store = canStore ? locations.filter(l => l.type === 'store') : []
  const shops = canShop
    ? locations.filter(l => l.type === 'shop' && l.is_active && (role !== 'seller' || l.id === ownLocationId))
    : []
  return [...store, ...shops]
}

export default function NewPurchasePage() {
  const navigate = useNavigate()
  const qc = useQueryClient()
  const { user } = useAuth()
  const access = useEntitlements()
  const role = user?.role
  const { can } = usePermissions()
  // Store purchases need purchases.record; a shop purchase also needs the base in direct_purchase_roles
  // (the seller base only that setting, as on the server).
  const canStore = access.hasModule('distribution') && can('purchases.record')
  const canShop = !!role && (access.directPurchaseRoles as readonly string[]).includes(role)
    && (role === 'seller' || can('purchases.record'))
  const tracksExpiry = access.hasModule('expiry_tracking')
  // A seller has no purchases list to return to.
  const doneTo = role === 'seller' ? '/' : '/purchases'
  const [locationId, setLocationId] = useState<number | ''>('')
  const [supplierName, setSupplierName] = useState('')
  // A supplier from Settings → Suppliers, or 'other' to type a one-off name.
  const [supplierChoice, setSupplierChoice] = useState<number | '' | 'other'>('')
  const { data: suppliers } = useQuery({
    queryKey: ['suppliers', 'active'],
    queryFn: () => suppliersApi.list(true).then(r => r.data.data),
  })
  const [invoiceNumber, setInvoiceNumber] = useState('')
  const [items, setItems] = useState<LineItem[]>([])
  const [productSearch, setProductSearch] = useState('')
  const [error, setError] = useState<string | null>(null)

  const { data: products } = useQuery({
    queryKey: ['products', 'search', productSearch],
    queryFn: () => productsApi.list({ search: productSearch, per_page: 500 }).then(r => r.data.data),
    enabled: productSearch.length >= 1,
  })

  const { data: locations } = useQuery({
    queryKey: ['locations'],
    queryFn: () => locationsApi.list().then(r => r.data.data),
    enabled: canStore || canShop,
  })
  const options = receiveOptions(locations ?? [], role, user?.location_id, canStore, canShop)
  // Default: the store when allowed, otherwise the first shop (a seller's own).
  const effectiveLocationId = locationId !== '' && options.some(o => o.id === locationId)
    ? locationId
    : (options[0]?.id ?? '')
  const selected = options.find(o => o.id === effectiveLocationId)
  // Mirrors StorePurchaseRequest::deliveryShop: an admin's or store keeper's shop purchase (with
  // the distribution module) goes through the store as a pending distribution the seller confirms.
  const viaDistribution = canStore && selected?.type === 'shop'

  const mutation = useMutation({
    mutationFn: (data: CreatePurchasePayload) => purchasesApi.create(data),
    onSuccess: res => {
      const created = res.data.data
      if (created?.pending_distribution) {
        toast.success(`Purchase recorded. Sent to ${selected?.name ?? 'the shop'} for the seller to confirm under Distributions.`)
        qc.invalidateQueries({ queryKey: ['distributions'] })
      } else {
        toast.success('Purchase recorded.')
      }
      qc.invalidateQueries({ queryKey: ['purchases'] })
      qc.invalidateQueries({ queryKey: ['stock'] })
      qc.invalidateQueries({ queryKey: ['stock-expiry'] })
      qc.invalidateQueries({ queryKey: ['stock-low'] })
      qc.invalidateQueries({ queryKey: ['dashboard'] })
      navigate(doneTo)
    },
    onError: (err: unknown) => setError(apiErrorMessage(err, 'Failed to record purchase.')),
  })

  const filtered = (products ?? []).filter(p => !items.find(i => i.product.id === p.id))

  const addProduct = (p: Product) => {
    setItems(prev => [...prev, { product: p, quantity: '1', unit_cost: Number(p.latest_cost), buyUnit: 'base', expiry_date: '', batch_number: '' }])
    setProductSearch('')
  }

  const updateItem = (idx: number, field: keyof LineItem, value: string | number) => {
    const safeValue = typeof value === 'number' && isNaN(value) ? 0 : value
    setItems(prev => prev.map((i, j) => j === idx ? { ...i, [field]: safeValue } : i))
  }

  /** Switching unit re-prices the cost from the last cost per single unit. */
  const setBuyUnit = (idx: number, buyUnit: 'base' | 'pack') => setItems(prev => prev.map((i, j) => {
    if (j !== idx || i.buyUnit === buyUnit) return i
    const base = Number(i.product.latest_cost)
    return { ...i, buyUnit, unit_cost: buyUnit === 'pack' ? base * Number(i.product.pack_size) : base }
  }))

  const handleSubmit = (e: React.SyntheticEvent) => {
    e.preventDefault()
    if (items.length === 0) { setError('Add at least one product.'); return }
    if (effectiveLocationId === '') { setError('Choose where to receive this purchase.'); return }
    for (const i of items) {
      const invalid = qtyError(i.quantity, i.buyUnit === 'pack' ? 'piece' : (i.product.measure ?? 'piece'))
      if (invalid) { setError(`${i.product.name}: ${invalid}`); return }
    }
    setError(null)
    mutation.mutate({
      location_id: effectiveLocationId,
      purchase_date: new Date().toISOString().split('T')[0],
      supplier_id: typeof supplierChoice === 'number' ? supplierChoice : undefined,
      supplier_name: supplierChoice === 'other' ? (supplierName.trim() || undefined) : undefined,
      invoice_number: invoiceNumber || undefined,
      items: items.map(i => ({
        product_id: i.product.id,
        quantity: Number(i.quantity.trim()),
        unit_cost: i.unit_cost,
        unit: i.buyUnit === 'pack' ? 'pack' as const : undefined,
        expiry_date: tracksExpiry && i.product.category_name !== 'Hair' ? (i.expiry_date || undefined) : undefined,
        batch_number: i.batch_number || undefined,
      })),
    })
  }

  if (!canStore && !canShop) {
    return (
      <div className="mx-auto max-w-2xl space-y-3">
        <h1 className="text-xl font-semibold text-gray-900">Record Purchase</h1>
        <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">
          Your role is not allowed to record purchases for this business.
        </p>
      </div>
    )
  }

  const showExpiry = (p: Product) => tracksExpiry && p.category_name !== 'Hair'

  return (
    <form onSubmit={handleSubmit} noValidate className="mx-auto max-w-2xl space-y-6">
      <h1 className="text-xl font-semibold text-gray-900">Record Purchase</h1>

      <div>
        <label htmlFor="purchase-location" className="block text-sm font-medium text-gray-700">Receive into</label>
        <select
          id="purchase-location"
          value={effectiveLocationId}
          onChange={e => setLocationId(e.target.value === '' ? '' : Number(e.target.value))}
          className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
        >
          {options.map(l => (
            <option key={l.id} value={l.id}>{l.type === 'store' ? `${l.name} (central store)` : l.name}</option>
          ))}
        </select>
        {viaDistribution && (
          <p className="mt-2 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800">
            This purchase goes to {selected?.name} as a distribution. The stock reaches the shop when its seller confirms it.
          </p>
        )}
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div>
          <label htmlFor="purchase-supplier" className="block text-sm font-medium text-gray-700">Supplier</label>
          <select id="purchase-supplier" value={supplierChoice}
            onChange={e => setSupplierChoice(e.target.value === '' ? '' : e.target.value === 'other' ? 'other' : Number(e.target.value))}
            className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600">
            <option value="">— No supplier —</option>
            {(suppliers ?? []).map(s => (
              <option key={s.id} value={s.id}>{s.name}{s.location ? ` (${s.location})` : ''}</option>
            ))}
            <option value="other">Other (type a name)</option>
          </select>
          {supplierChoice === 'other' && (
            <input aria-label="Supplier name" placeholder="Supplier name" maxLength={100} value={supplierName} onChange={e => setSupplierName(e.target.value)}
              className="mt-2 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
          )}
          {(suppliers ?? []).length === 0 && (
            <p className="mt-1 text-xs text-gray-400">Add suppliers under Settings → Suppliers.</p>
          )}
        </div>
        <div>
          <label className="block text-sm font-medium text-gray-700">Invoice Number</label>
          <input value={invoiceNumber} onChange={e => setInvoiceNumber(e.target.value)}
            className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
      </div>

      <div>
        <label className="block text-sm font-medium text-gray-700 mb-2">Products Purchased</label>
        <div className="relative">
          <input type="text" placeholder="Search products…" value={productSearch} onChange={e => setProductSearch(e.target.value)}
            className="block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
          {productSearch && filtered.length > 0 && (
            <div className="absolute z-10 mt-1 w-full rounded-md border border-gray-200 bg-white shadow-lg max-h-64 overflow-y-auto">
              {filtered.map(p => (
                <button key={p.id} type="button" onClick={() => addProduct(p)}
                  className="flex w-full items-center gap-2 px-4 py-2 text-sm hover:bg-gray-50">
                  <Plus size={14} className="text-primary-600" /> {p.name}
                </button>
              ))}
            </div>
          )}
        </div>

        {items.length > 0 && (
          <div className="mt-3 space-y-3">
            {items.map((item, idx) => (
              <div key={item.product.id} className="rounded-md border border-gray-200 p-3 space-y-2">
                <div className="flex items-center justify-between">
                  <span className="text-sm font-medium">{item.product.name}</span>
                  <div className="flex items-center gap-3">
                    <span className="text-xs text-gray-500">
                      Line total: <span className="font-medium text-gray-800">{lineTotal(item.unit_cost, item.quantity).toLocaleString('en-US')} TZS</span>
                    </span>
                    <button
                      type="button"
                      onClick={() => setItems(p => p.filter((_, j) => j !== idx))}
                      className="text-gray-300 hover:text-red-500"
                      aria-label={`Remove ${item.product.name}`}
                    >
                      <Trash2 size={14} />
                    </button>
                  </div>
                </div>
                {item.product.pack_size ? (
                  <div className="flex items-center gap-2 text-xs">
                    <label htmlFor={`purchase-unit-${item.product.id}`} className="text-gray-500">Buy by</label>
                    <select
                      id={`purchase-unit-${item.product.id}`}
                      value={item.buyUnit}
                      onChange={e => setBuyUnit(idx, e.target.value as 'base' | 'pack')}
                      className="rounded border border-gray-200 h-8 px-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
                    >
                      <option value="base">Single {item.product.unit || 'unit'}</option>
                      <option value="pack">{item.product.pack_name} of {item.product.pack_size}</option>
                    </select>
                    {item.buyUnit === 'pack' && (
                      <span className="text-gray-500">= {(Number(item.quantity) * Number(item.product.pack_size) || 0).toLocaleString('en-US')} into stock; cost is per {item.product.pack_name?.toLowerCase()}</span>
                    )}
                  </div>
                ) : null}
                <div className={`grid gap-2 text-xs ${showExpiry(item.product) ? 'grid-cols-4' : 'grid-cols-3'}`}>
                  <div>
                    <label htmlFor={`purchase-qty-${item.product.id}`} className="text-gray-500">Qty{measureSuffix(item.product.measure) ? ` (${measureSuffix(item.product.measure)})` : ''}</label>
                    <input
                      id={`purchase-qty-${item.product.id}`}
                      type="number" {...qtyInputProps(item.buyUnit === 'pack' ? 'piece' : (item.product.measure ?? 'piece'))} value={item.quantity}
                      onChange={e => updateItem(idx, 'quantity', e.target.value)}
                      className="mt-1 block w-full rounded border border-gray-200 h-8 px-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
                    />
                  </div>
                  <div>
                    <label htmlFor={`purchase-cost-${item.product.id}`} className="text-gray-500">Cost (TZS)</label>
                    <input
                      id={`purchase-cost-${item.product.id}`}
                      type="number" min={0} value={item.unit_cost}
                      onChange={e => updateItem(idx, 'unit_cost', e.target.value === '' ? 0 : Number(e.target.value))}
                      className="mt-1 block w-full rounded border border-gray-200 h-8 px-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
                    />
                  </div>
                  <div>
                    <label htmlFor={`purchase-batch-${item.product.id}`} className="text-gray-500">Batch #</label>
                    <input
                      id={`purchase-batch-${item.product.id}`}
                      type="text" value={item.batch_number}
                      onChange={e => updateItem(idx, 'batch_number', e.target.value)}
                      className="mt-1 block w-full rounded border border-gray-200 h-8 px-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
                    />
                  </div>
                  {showExpiry(item.product) && (
                    <div>
                      <label htmlFor={`purchase-expiry-${item.product.id}`} className="text-gray-500">Expiry</label>
                      <input
                        id={`purchase-expiry-${item.product.id}`}
                        type="date" value={item.expiry_date}
                        onChange={e => updateItem(idx, 'expiry_date', e.target.value)}
                        className="mt-1 block w-full rounded border border-gray-200 h-8 px-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
                      />
                    </div>
                  )}
                </div>
              </div>
            ))}

            <div className="rounded-lg border border-gray-200 p-4 text-right">
              <span className="text-sm text-gray-500">Total Cost: </span>
              <span className="text-lg font-semibold text-gray-900">
                {(Math.round(items.reduce((sum, i) => sum + lineTotal(i.unit_cost, i.quantity) * 100, 0)) / 100).toLocaleString('en-US')} TZS
              </span>
            </div>
          </div>
        )}
      </div>

      {error && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}

      <div className="flex gap-3">
        <button type="button" onClick={() => navigate(doneTo)} className="rounded-md border border-gray-200 px-4 h-10 text-sm hover:bg-gray-50">Cancel</button>
        <button type="submit" disabled={mutation.isPending} className="rounded-md bg-primary-600 px-6 h-10 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
          {mutation.isPending ? 'Recording…' : 'Record Purchase'}
        </button>
      </div>
    </form>
  )
}
