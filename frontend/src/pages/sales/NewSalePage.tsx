import { useCallback, useEffect, useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { salesApi, type CreateSalePayload } from '@/api/sales'
import { servicesApi, type Service } from '@/api/services'
import { clientPricesApi } from '@/api/clientPrices'
import { bestServicePrice } from '@/lib/pricing'
import { productsApi, type Product } from '@/api/products'
import { clientsApi } from '@/api/clients'
import { locationsApi } from '@/api/locations'
import { stockApi } from '@/api/stock'
import { useAuth } from '@/contexts/AuthContext'
import { useEntitlements } from '@/hooks/useEntitlements'
import { usePermissions } from '@/hooks/usePermissions'
import { groupByType, LEGACY_PAYMENT_METHODS, paymentMethodsApi } from '@/api/paymentMethods'
import { formatQty, lineTotal, isValidQty, measureSuffix, parseQty, PORTIONS, qtyInputProps } from '@/lib/quantity'
import { Modal, primaryButton, secondaryButton } from '@/components/platform/platformUi'


interface LineItem {
  product: Product
  quantity: number
  /** What the seller typed (so "0." and "0.1" can be entered); `quantity` is its numeric value. */
  qtyText: string
  /** The last quantity text that was accepted (or confirmed); cancelling the stock prompt restores it. */
  committedText: string
  /** The over-stock quantity the seller already confirmed, so it is asked only once per value. */
  confirmedQty: number | null
  priceTier: 'wholesale' | 'retail' | 'custom' | 'customer'
  unitPrice: number
  lineTotal: number
  priceOverridden: boolean
  /** Stationery: sold by the pack (quantity in packs at the pack price) or by the single unit. */
  sellUnit: 'base' | 'pack'
}

/** A stationery service line: whole charged units at the service's fixed price. */
interface ServiceLine {
  service: Service
  /** As typed; a whole number of charged units. */
  qtyText: string
  duplex: boolean
}

const serviceUnits = (l: ServiceLine) => (/^\d+$/.test(l.qtyText.trim()) ? Number(l.qtyText) : NaN)

/** A pack line is counted in whole packs, whatever the product's measure. */
const lineMeasure = (i: LineItem) => (i.sellUnit === 'pack' ? 'piece' : i.product.measure)

/** Line pricing: wholesale at the threshold only with the wholesale_tier module (the server uses retail otherwise). */
export function computeItem(product: Product, quantity: number, wholesaleTier = true, sellUnit: 'base' | 'pack' = 'base', customerUnit: number | null = null): LineItem {
  const byPack = sellUnit === 'pack' && !!product.pack_size
  // A pack is always at its own price (no wholesale tier), like the server.
  const isWholesale = !byPack && wholesaleTier && quantity >= parseQty(product.wholesale_threshold)
  let unitPrice = Number(byPack ? product.pack_price : isWholesale ? product.wholesale_price : product.retail_price)
  let priceTier: LineItem['priceTier'] = isWholesale ? 'wholesale' : 'retail'
  // Stationery: the client's agreed price per single unit (a pack is that × its size), when lower.
  if (customerUnit != null) {
    const agreed = byPack ? customerUnit * Number(product.pack_size) : customerUnit
    if (agreed < unitPrice) { unitPrice = agreed; priceTier = 'customer' }
  }
  const qtyText = String(quantity)
  return { product, quantity, qtyText, committedText: qtyText, confirmedQty: null, priceTier, unitPrice, lineTotal: lineTotal(unitPrice, quantity), priceOverridden: false, sellUnit: byPack ? 'pack' : 'base' }
}

export default function NewSalePage() {
  const navigate = useNavigate()
  const qc = useQueryClient()
  const { user } = useAuth()
  const isAdmin = user?.role === 'admin'
  const access = useEntitlements()
  const hasCustomers = access.hasModule('customers')
  const wholesaleTier = access.hasModule('wholesale_tier')
  const stationery = access.businessType === 'stationery'

  const { can } = usePermissions()
  const canDiscount = can('sales.discount')
  const canOverridePrice = can('sales.price_override')
  // The business's active payment methods; the first one is the default. If the list cannot
  // load (e.g. an older backend without /payment-methods), fall back to the legacy five.
  const { data: loadedMethods, isError: methodsFailed } = useQuery({
    queryKey: ['payment-methods'],
    queryFn: () => paymentMethodsApi.list().then(r => r.data.data),
    staleTime: 5 * 60_000,
  })
  const paymentMethods = loadedMethods ?? (methodsFailed ? LEGACY_PAYMENT_METHODS : undefined)
  const [pickedMethod, setPaymentMethod] = useState('')
  const paymentMethod = pickedMethod || paymentMethods?.[0]?.code || ''
  const [discount, setDiscount] = useState(0)
  const [clientId, setClientId] = useState<number | ''>('')
  const [locationId, setLocationId] = useState<number | ''>('')
  const [items, setItems] = useState<LineItem[]>([])
  const [serviceLines, setServiceLines] = useState<ServiceLine[]>([])
  const [productSearch, setProductSearch] = useState('')
  const [error, setError] = useState<string | null>(null)
  // The stock prompt: a measured line whose committed quantity is more than the location holds.
  const [stockPrompt, setStockPrompt] = useState<{ idx: number; qty: number; stock: number } | null>(null)

  const { data: products } = useQuery({
    queryKey: ['products', 'search', productSearch],
    queryFn: () => productsApi.list({ search: productSearch, per_page: 500 }).then(r => r.data.data),
    enabled: productSearch.length >= 1,
  })
  // Stationery: the services on sale now (active, activity on).
  const { data: servicesForSale } = useQuery({
    queryKey: ['services', 'for-sale'],
    queryFn: () => servicesApi.list(true).then(r => r.data.data),
    enabled: stationery,
  })
  const addService = (id: number) => {
    const service = servicesForSale?.find(sv => sv.id === id)
    if (service) setServiceLines(prev => [...prev, { service, qtyText: '1', duplex: false }])
  }
  const setServiceLine = (idx: number, patch: Partial<ServiceLine>) => setServiceLines(prev => prev.map((l, j) => j === idx ? { ...l, ...patch } : l))
  const hasInvalidServiceQty = serviceLines.some(l => !(serviceUnits(l) >= 1))

  // Stationery (P2-5): the chosen client's agreed prices; the lowest price applies, as on the server.
  const { data: clientPrices } = useQuery({
    queryKey: ['client-prices', clientId],
    queryFn: () => clientPricesApi.list(Number(clientId)).then(r => r.data.data),
    enabled: stationery && hasCustomers && clientId !== '',
  })
  const agreedProducts = useMemo(() => new Map((clientId === '' ? [] : clientPrices ?? []).filter(p => p.product_id).map(p => [p.product_id as number, Number(p.price)])), [clientPrices, clientId])
  const agreedServices = useMemo(() => new Map((clientId === '' ? [] : clientPrices ?? []).filter(p => p.service_id).map(p => [p.service_id as number, Number(p.price)])), [clientPrices, clientId])
  const agreedFor = useCallback((p: Product) => agreedProducts.get(p.id) ?? null, [agreedProducts])
  const servicePrice = (l: ServiceLine) => bestServicePrice(l.service, serviceUnits(l) >= 1 ? serviceUnits(l) : 1, agreedServices.get(l.service.id))
  const serviceTotal = (l: ServiceLine) => (serviceUnits(l) > 0 ? lineTotal(servicePrice(l).price, serviceUnits(l)) : 0)
  // A different client re-prices the lines that were not changed by hand.
  useEffect(() => {
    setItems(prev => prev.map(i => i.priceOverridden ? i : {
      ...computeItem(i.product, i.quantity, wholesaleTier, i.sellUnit, agreedFor(i.product)),
      qtyText: i.qtyText, committedText: i.committedText, confirmedQty: i.confirmedQty,
    }))
  }, [agreedFor, wholesaleTier])

  // Effective location: admin picks one, seller uses their own
  const effectiveLocationId = isAdmin
    ? (locationId || undefined)
    : (user?.location_id ?? undefined)

  const { data: clients } = useQuery({
    queryKey: ['clients', 'sale', effectiveLocationId],
    queryFn: () => clientsApi.list(1, effectiveLocationId).then(r => r.data.data),
    enabled: !!effectiveLocationId && hasCustomers,
  })
  const { data: locationsData } = useQuery({
    queryKey: ['locations'],
    queryFn: () => locationsApi.list().then(r => r.data.data),
    enabled: isAdmin,
  })
  const { data: stockData } = useQuery({
    queryKey: ['stock'],
    queryFn: () => stockApi.current().then(r => r.data.data),
  })

  // product_id → stock qty for the active selling location
  const stockAtLocation = useMemo(() => {
    const effectiveLocId = isAdmin ? (locationId || null) : (user?.location_id ?? null)
    if (!effectiveLocId || !stockData) return null
    const map = new Map<number, number>()
    for (const row of stockData) {
      if (row.location_id === effectiveLocId) map.set(row.product_id, parseQty(row.current_stock))
    }
    return map
  }, [stockData, locationId, isAdmin, user?.location_id])

  const mutation = useMutation({
    mutationFn: (data: CreateSalePayload) => salesApi.create(data),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['sales'] })
      qc.invalidateQueries({ queryKey: ['stock'] })
      qc.invalidateQueries({ queryKey: ['stock-expiry'] })
      qc.invalidateQueries({ queryKey: ['stock-low'] })
      qc.invalidateQueries({ queryKey: ['dashboard'] })
      navigate('/sales')
    },
    onError: (err: unknown) => setError(err instanceof Error ? err.message : 'Failed to record sale. Please try again.'),
  })

  const subtotal = useMemo(
    () => Math.round((items.reduce((sum, i) => sum + i.lineTotal, 0) + serviceLines.reduce((sum, l) => sum + serviceTotal(l), 0)) * 100) / 100,
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [items, serviceLines, agreedServices],
  )
  const noLines = items.length === 0 && serviceLines.length === 0
  const total = Math.max(0, subtotal - discount)

  const filtered = (products ?? []).filter(p => {
    if (!p.name.toLowerCase().includes(productSearch.toLowerCase())) return false
    if (items.find(i => i.product.id === p.id)) return false
    // hide products we know have zero or negative stock at the selling location
    if (stockAtLocation && stockAtLocation.has(p.id) && (stockAtLocation.get(p.id)! <= 0)) return false
    return true
  })

  const addProduct = (p: Product) => { setItems(prev => [...prev, computeItem(p, 1, wholesaleTier, 'base', agreedFor(p))]); setProductSearch('') }
  /** The line re-priced for a quantity text, keeping the confirmed/committed bookkeeping. */
  const withQty = (i: LineItem, text: string): LineItem => {
    const qty = parseQty(text)
    const priced = i.priceOverridden
      ? { ...i, quantity: qty, lineTotal: lineTotal(i.unitPrice, qty) }
      : { ...computeItem(i.product, qty, wholesaleTier, i.sellUnit, agreedFor(i.product)), confirmedQty: i.confirmedQty, committedText: i.committedText }
    return { ...priced, qtyText: text }
  }
  /** Typing: updates the line live; the stock prompt waits until the value is committed (blur, portion tap or submit). */
  const updateQty = (idx: number, text: string) => setItems(prev => prev.map((i, j) => j === idx ? withQty(i, text) : i))
  const overStock = (item: LineItem): number | null => {
    if (lineMeasure(item) === 'piece' || !isValidQty(item.qtyText, item.product.measure)) return null
    const stock = stockAtLocation?.get(item.product.id)
    if (stock === undefined || item.quantity <= stock || item.confirmedQty === item.quantity) return null
    return stock
  }
  /** Commit point: blur of the quantity field, or a portion tap. */
  const commitQty = (idx: number, source: LineItem[] = items) => {
    const item = source[idx]
    if (!item) return false
    const stock = overStock(item)
    if (stock === null) {
      if (isValidQty(item.qtyText, lineMeasure(item))) setItems(prev => prev.map((i, j) => j === idx ? { ...i, committedText: i.qtyText } : i))
      return true
    }
    setStockPrompt({ idx, qty: item.quantity, stock })
    return false
  }
  const setPortion = (idx: number, value: number) => {
    const next = items.map((i, j) => j === idx ? withQty(i, String(value)) : i)
    setItems(next)
    commitQty(idx, next)
  }
  const confirmStockPrompt = () => {
    if (!stockPrompt) return
    const { idx, qty } = stockPrompt
    setItems(prev => prev.map((i, j) => j === idx ? { ...i, confirmedQty: qty, committedText: i.qtyText } : i))
    setStockPrompt(null)
  }
  const cancelStockPrompt = () => {
    if (!stockPrompt) return
    const { idx } = stockPrompt
    setItems(prev => prev.map((i, j) => j === idx ? withQty(i, i.committedText) : i))
    setStockPrompt(null)
  }
  const updatePrice = (idx: number, price: number) => setItems(prev => prev.map((i, j) => {
    if (j !== idx) return i
    const safePrice = isNaN(price) || price < 0 ? i.unitPrice : price
    return { ...i, unitPrice: safePrice, lineTotal: lineTotal(safePrice, i.quantity), priceTier: 'custom', priceOverridden: true }
  }))
  /** Switching unit starts the line again at 1, priced for that unit. */
  const setSellUnit = (idx: number, unit: 'base' | 'pack') => setItems(prev => prev.map((i, j) => j === idx && i.sellUnit !== unit ? computeItem(i.product, 1, wholesaleTier, unit, agreedFor(i.product)) : i))
  const hasInvalidQty = items.some(i => !isValidQty(i.qtyText, lineMeasure(i)))

  const handleSubmit = (e: React.SyntheticEvent) => {
    e.preventDefault()
    if (noLines) { setError(stationery ? 'Add at least one product or service.' : 'Add at least one product.'); return }
    if (hasInvalidQty || hasInvalidServiceQty) { setError('Enter a valid quantity for every line.'); return }
    // Enter in a quantity field submits without a blur, so check the over-stock lines here too.
    const pendingIdx = items.findIndex(i => overStock(i) !== null)
    if (pendingIdx >= 0) { commitQty(pendingIdx); return }
    if (isAdmin && !locationId) { setError('Select a location for this sale.'); return }
    if (!paymentMethod) { setError('Choose a payment method.'); return }
    mutation.mutate({
      payment_method: paymentMethod,
      sale_date: new Date().toISOString().split('T')[0],
      location_id: isAdmin && locationId ? Number(locationId) : undefined,
      client_id: hasCustomers ? (clientId || undefined) : undefined,
      discount_amount: canDiscount ? (discount || undefined) : undefined,
      items: items.map(i => ({ product_id: i.product.id, quantity: i.quantity, unit_price: i.priceOverridden ? i.unitPrice : undefined, unit: i.sellUnit === 'pack' ? 'pack' as const : undefined })),
      services: serviceLines.length > 0
        ? serviceLines.map(l => ({ service_id: l.service.id, quantity: serviceUnits(l), duplex: l.service.has_per_sheet ? l.duplex : undefined }))
        : undefined,
    })
  }

  return (
    <form onSubmit={handleSubmit} className="mx-auto max-w-2xl space-y-6">
      <h1 className="text-xl font-semibold text-gray-900">New Sale</h1>

      {/* Admin-only: location selector */}
      {isAdmin && (
        <div>
          <label htmlFor="sale-location" className="block text-sm font-medium text-gray-700">
            Sale Location <span className="text-red-500">*</span>
          </label>
          <select
            id="sale-location"
            value={locationId}
            onChange={e => { setLocationId(e.target.value === '' ? '' : Number(e.target.value)); setClientId('') }}
            className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
            required
          >
            <option value="">— Select location —</option>
            {(locationsData ?? []).filter(l => l.is_active).map(l => (
              <option key={l.id} value={l.id}>
                {l.name} ({l.type})
              </option>
            ))}
          </select>
          <p className="mt-1 text-xs text-gray-400">Stock will be deducted from this location.</p>
        </div>
      )}

      {/* Product search */}
      <div>
        <label className="block text-sm font-medium text-gray-700 mb-2">Products</label>
        <div className="relative">
          <input type="text" placeholder="Search products to add…" value={productSearch} onChange={e => setProductSearch(e.target.value)}
            disabled={isAdmin && !locationId}
            className="block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600 disabled:bg-gray-50 disabled:text-gray-400" />
          {isAdmin && !locationId && (
            <p className="mt-1 text-xs text-gray-400">Select a location above to see available stock.</p>
          )}
          {productSearch && filtered.length > 0 && (
            <div className="absolute z-10 mt-1 w-full rounded-md border border-gray-200 bg-white shadow-lg max-h-64 overflow-y-auto">
              {filtered.map(p => (
                <button key={p.id} type="button" onClick={() => addProduct(p)}
                  className="flex w-full items-center justify-between px-4 py-2 text-left text-sm hover:bg-gray-50">
                  <span className="flex items-center gap-2"><Plus size={14} className="text-primary-600" />{p.name}</span>
                  <span className="text-xs text-gray-400">{Number(p.retail_price).toLocaleString('en-US')} TZS</span>
                </button>
              ))}
            </div>
          )}
        </div>

        {/* Line items */}
        {items.length > 0 && (
          <div className="mt-3 overflow-x-auto rounded-lg border border-gray-200">
            <table className="min-w-full text-sm">
              <thead className="bg-gray-50 text-xs text-gray-500">
                <tr>
                  <th className="px-4 py-2 text-left">Product</th>
                  <th className="px-4 py-2 text-center">Qty</th>
                  <th className="px-4 py-2 text-right">Price</th>
                  <th className="px-4 py-2 text-right">Total</th>
                  <th className="w-8" />
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100">
                {items.map((item, idx) => (
                  <tr key={item.product.id}>
                    <td className="px-4 py-2">
                      {item.product.name}
                      {(wholesaleTier || item.priceTier === 'custom' || item.priceTier === 'customer') && (
                        <span className="ml-2 rounded-full bg-gray-100 px-1.5 py-0.5 text-xs text-gray-500">{item.priceTier}</span>
                      )}
                      {item.product.pack_size ? (
                        <div className="mt-1">
                          <select
                            value={item.sellUnit}
                            onChange={e => setSellUnit(idx, e.target.value as 'base' | 'pack')}
                            aria-label={`Sell ${item.product.name} by`}
                            className="rounded border border-gray-200 h-7 px-1 text-xs focus:outline-none focus:ring-1 focus:ring-primary-600"
                          >
                            <option value="base">Single {item.product.unit || 'unit'}</option>
                            <option value="pack">{item.product.pack_name} of {item.product.pack_size}</option>
                          </select>
                        </div>
                      ) : null}
                    </td>
                    <td className="px-4 py-2 text-center">
                      {lineMeasure(item) === 'piece' ? (
                        <input
                          type="number"
                          {...qtyInputProps('piece')}
                          value={item.qtyText}
                          onChange={e => updateQty(idx, e.target.value)}
                          aria-label={`Quantity for ${item.product.name}`}
                          className="w-16 rounded border border-gray-300 h-8 px-2 text-center text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
                        />
                      ) : (
                        <div className="space-y-1">
                          <div className="flex items-center justify-center gap-1">
                            <input
                              type="text"
                              inputMode={qtyInputProps(item.product.measure).inputMode}
                              value={item.qtyText}
                              onChange={e => updateQty(idx, e.target.value)}
                              onBlur={() => commitQty(idx)}
                              aria-label={`Quantity for ${item.product.name}`}
                              aria-invalid={!isValidQty(item.qtyText, item.product.measure)}
                              className="w-20 rounded border border-gray-300 h-8 px-2 text-center text-sm focus:outline-none focus:ring-1 focus:ring-primary-600 aria-[invalid=true]:border-red-500"
                            />
                            <span className="text-xs text-gray-500">{measureSuffix(item.product.measure)}</span>
                          </div>
                          <div className="flex justify-center gap-1">
                            {PORTIONS.map(p => (
                              <button key={p.label} type="button" onClick={() => setPortion(idx, p.value)}
                                className="rounded border border-gray-200 px-1.5 text-xs text-gray-600 hover:bg-gray-50">{p.label}</button>
                            ))}
                          </div>
                        </div>
                      )}
                    </td>
                    <td className="px-4 py-2 text-right">
                      <input
                        type="number"
                        min={0}
                        value={item.unitPrice}
                        onChange={e => updatePrice(idx, Number(e.target.value))}
                        disabled={!canOverridePrice}
                        title={canOverridePrice ? undefined : 'Your role cannot change the price'}
                        aria-label={`Unit price for ${item.product.name}`}
                        className="w-28 rounded border border-gray-300 h-8 px-2 text-right text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
                      />
                    </td>
                    <td className="px-4 py-2 text-right font-medium">{item.lineTotal.toLocaleString('en-US')}</td>
                    <td className="px-2">
                      <button
                        type="button"
                        onClick={() => setItems(p => p.filter((_, j) => j !== idx))}
                        className="text-gray-300 hover:text-red-500"
                        aria-label={`Remove ${item.product.name}`}
                      >
                        <Trash2 size={14} />
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {/* Services (stationery): materials leave the shop's stock when the sale is recorded */}
      {stationery && (
        <div>
          <label htmlFor="sale-add-service" className="block text-sm font-medium text-gray-700 mb-2">Services</label>
          <select
            id="sale-add-service"
            value=""
            onChange={e => { if (e.target.value) addService(Number(e.target.value)) }}
            disabled={isAdmin && !locationId}
            className="block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600 disabled:bg-gray-50"
          >
            <option value="">{(servicesForSale ?? []).length === 0 ? 'No services on sale' : 'Add a service…'}</option>
            {(servicesForSale ?? []).filter(sv => !serviceLines.some(l => l.service.id === sv.id)).map(sv => (
              <option key={sv.id} value={sv.id}>{sv.name} — {Number(sv.price).toLocaleString('en-US')} / {sv.charge_unit}</option>
            ))}
          </select>
          {serviceLines.length > 0 && (
            <div className="mt-3 overflow-x-auto rounded-lg border border-gray-200">
              <table className="min-w-full text-sm">
                <thead className="bg-gray-50 text-xs text-gray-500">
                  <tr>
                    <th className="px-4 py-2 text-left">Service</th>
                    <th className="px-4 py-2 text-center">Qty</th>
                    <th className="px-4 py-2 text-right">Price</th>
                    <th className="px-4 py-2 text-right">Total</th>
                    <th className="w-8" />
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100">
                  {serviceLines.map((l, idx) => (
                    <tr key={l.service.id}>
                      <td className="px-4 py-2">
                        {l.service.name}
                        {l.service.has_per_sheet && (
                          <label className="mt-1 flex items-center gap-1 text-xs text-gray-600">
                            <input type="checkbox" checked={l.duplex} onChange={e => setServiceLine(idx, { duplex: e.target.checked })}
                              aria-label={`Duplex for ${l.service.name}`} className="h-3.5 w-3.5 rounded border-gray-300 text-primary-600" />
                            Duplex (two sides per sheet)
                          </label>
                        )}
                      </td>
                      <td className="px-4 py-2 text-center">
                        <input type="number" min={1} step={1} value={l.qtyText} onChange={e => setServiceLine(idx, { qtyText: e.target.value })}
                          aria-label={`Quantity for ${l.service.name}`} aria-invalid={!(serviceUnits(l) >= 1)}
                          className="w-16 rounded border border-gray-300 h-8 px-2 text-center text-sm focus:outline-none focus:ring-1 focus:ring-primary-600 aria-[invalid=true]:border-red-500" />
                        <span className="ml-1 text-xs text-gray-500">{l.service.charge_unit}</span>
                      </td>
                      <td className="px-4 py-2 text-right">
                        {servicePrice(l).price.toLocaleString('en-US')}
                        {servicePrice(l).label && <span className="block text-xs text-primary-700">{servicePrice(l).label}</span>}
                      </td>
                      <td className="px-4 py-2 text-right font-medium">{serviceTotal(l).toLocaleString('en-US')}</td>
                      <td className="px-2">
                        <button type="button" onClick={() => setServiceLines(p => p.filter((_, j) => j !== idx))} className="text-gray-300 hover:text-red-500" aria-label={`Remove ${l.service.name}`}>
                          <Trash2 size={14} />
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {/* Client (optional; customers module) */}
      {hasCustomers && <div>
        <label htmlFor="sale-client" className="block text-sm font-medium text-gray-700">
          Client <span className="text-gray-400 font-normal">(optional)</span>
        </label>
        <select
          id="sale-client"
          value={clientId}
          onChange={e => setClientId(e.target.value === '' ? '' : Number(e.target.value))}
          className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
        >
          <option value="">— No client —</option>
          {(clients ?? []).map(c => (
            <option key={c.id} value={c.id}>
              {c.name}{c.phone ? ` (${c.phone})` : ''}
            </option>
          ))}
        </select>
      </div>}

      {/* Payment + discount */}
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div>
          <label htmlFor="sale-payment" className="block text-sm font-medium text-gray-700">Payment Method</label>
          <select id="sale-payment" value={paymentMethod} onChange={e => setPaymentMethod(e.target.value)}
            className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600">
            {!paymentMethods && <option value="">Loading…</option>}
            {groupByType(paymentMethods ?? []).map(g => (
              <optgroup key={g.type} label={g.label}>
                {g.items.map(m => <option key={m.code} value={m.code}>{m.name}</option>)}
              </optgroup>
            ))}
          </select>
        </div>
        <div>
          <label htmlFor="sale-discount" className="block text-sm font-medium text-gray-700">Discount (TZS)</label>
          <input id="sale-discount" type="number" min={0} value={discount} disabled={!canDiscount} onChange={e => { const v = e.target.value === '' ? 0 : Number(e.target.value); setDiscount(isNaN(v) ? 0 : v) }}
            className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
      </div>

      {/* Total */}
      <div className="rounded-lg border border-gray-200 p-4 text-right space-y-1">
        <div className="text-sm text-gray-500">Subtotal: {subtotal.toLocaleString('en-US')} TZS</div>
        {discount > 0 && <div className="text-sm text-gray-500">Discount: -{discount.toLocaleString('en-US')} TZS</div>}
        <div className="text-lg font-semibold text-gray-900">Total: {total.toLocaleString('en-US')} TZS</div>
      </div>

      {error && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}

      <div className="flex gap-3">
        <button type="button" onClick={() => navigate('/sales')} className="rounded-md border border-gray-200 px-4 h-10 text-sm hover:bg-gray-50">Cancel</button>
        <button type="submit" disabled={mutation.isPending || noLines || hasInvalidQty || hasInvalidServiceQty}
          className="flex-1 rounded-md bg-primary-600 h-10 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
          {mutation.isPending ? 'Recording…' : `Record Sale — ${total.toLocaleString('en-US')} TZS`}
        </button>
      </div>
      {stockPrompt && (() => {
        const item = items[stockPrompt.idx]
        const suffix = measureSuffix(item?.product.measure)
        return (
          <Modal title="Check quantity" onClose={cancelStockPrompt}>
            <p className="text-sm text-gray-700">
              {`Sell ${formatQty(stockPrompt.qty)} ${suffix}? The shop has ${formatQty(stockPrompt.stock)} ${suffix}.`}
            </p>
            <div className="mt-5 flex justify-end gap-2">
              <button type="button" onClick={cancelStockPrompt} className={secondaryButton}>Cancel</button>
              <button type="button" onClick={confirmStockPrompt} className={primaryButton}>Sell anyway</button>
            </div>
          </Modal>
        )
      })()}
    </form>
  )
}
