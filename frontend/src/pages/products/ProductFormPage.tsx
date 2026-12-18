import { useEffect, useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { productsApi, type ProductPayload, type ProductUsage } from '@/api/products'
import { categoriesApi } from '@/api/categories'
import { useEntitlements } from '@/hooks/useEntitlements'
import { usePermissions } from '@/hooks/usePermissions'
import { useBusinessBrand, DEFAULT_WHOLESALE_THRESHOLD } from '@/hooks/useBusinessBrand'
import { apiErrorMessage } from '@/lib/utils'
import { measureSuffix, parseQty, qtyInputProps, type Measure } from '@/lib/quantity'

const MEASURE_OPTIONS: Array<{ value: Measure; label: string }> = [
  { value: 'piece', label: 'Piece' },
  { value: 'kg', label: 'Kilogram (kg)' },
  { value: 'litre', label: 'Litre (L)' },
  { value: 'metre', label: 'Metre (m)' },
]

export default function ProductFormPage() {
  const { id } = useParams<{ id?: string }>()
  const isEdit = !!id
  const navigate = useNavigate()
  const qc = useQueryClient()
  // Without the wholesale_tier module every sale is at retail: the wholesale fields are hidden.
  const entitlements = useEntitlements()
  const wholesaleTier = entitlements.hasModule('wholesale_tier')
  // Products sold by measure (kg, litre, metre) need the module; without it every product is a piece.
  const measuredProducts = entitlements.hasModule('measured_products')
  // Stationery products also carry a pack (bought and sold as a whole) and descriptive details.
  const stationery = entitlements.businessType === 'stationery'
  // Prices (and the threshold) need products.set_prices: a create without it is always refused,
  // an edit without it leaves the price fields out.
  const { can } = usePermissions()
  const canSetPrices = can('products.set_prices')
  // Add a category right here when the one needed is not in the list (needs categories.manage).
  const canAddCategory = can('categories.manage')
  const [addingCategory, setAddingCategory] = useState(false)
  const [newCategory, setNewCategory] = useState('')
  const [categoryError, setCategoryError] = useState<string | null>(null)
  const defaultThreshold = useBusinessBrand()?.defaultWholesaleThreshold ?? DEFAULT_WHOLESALE_THRESHOLD

  const [categoryId, setCategoryId] = useState<number | ''>('')
  const [name, setName] = useState('')
  const [sku, setSku] = useState('')
  const [unit, setUnit] = useState('')
  const [wholesaleThreshold, setWholesaleThreshold] = useState(() => String(defaultThreshold))
  // A new product follows the business default (it may load after mount) until the field is edited.
  const [thresholdTouched, setThresholdTouched] = useState(false)
  useEffect(() => {
    if (!isEdit && !thresholdTouched) setWholesaleThreshold(String(defaultThreshold))
  }, [isEdit, thresholdTouched, defaultThreshold])
  const [wholesalePrice, setWholesalePrice] = useState('')
  const [retailPrice, setRetailPrice] = useState('')
  const [isActive, setIsActive] = useState(true)
  const [measure, setMeasure] = useState<Measure>('piece')
  const [packName, setPackName] = useState('')
  const [packSize, setPackSize] = useState('')
  const [packPrice, setPackPrice] = useState('')
  const [brand, setBrand] = useState('')
  const [specification, setSpecification] = useState('')
  const [size, setSize] = useState('')
  const [usage, setUsage] = useState<ProductUsage>('both')
  // The payload held back while the measure-change confirmation is open.
  const thresholdInput = qtyInputProps(measure)
  const [pendingPayload, setPendingPayload] = useState<ProductPayload | null>(null)
  const [error, setError] = useState<string | null>(null)

  const { data: categories } = useQuery({
    queryKey: ['categories'],
    queryFn: () => categoriesApi.list().then(r => r.data.data),
  })

  const createCategory = useMutation({
    mutationFn: (name: string) => categoriesApi.create({ name }).then(r => r.data.data),
    onSuccess: (cat) => {
      // Show it at once and select it; the list refetches in the background.
      qc.setQueryData<typeof categories>(['categories'], cur => [...(cur ?? []), cat].sort((a, b) => a.name.localeCompare(b.name)))
      void qc.invalidateQueries({ queryKey: ['categories'] })
      setCategoryId(cat.id)
      setAddingCategory(false)
      setNewCategory('')
      setCategoryError(null)
    },
    onError: (err) => setCategoryError(apiErrorMessage(err, 'Could not add the category.')),
  })
  const submitCategory = () => {
    const name = newCategory.trim()
    if (!name) { setCategoryError('Enter the category name.'); return }
    createCategory.mutate(name)
  }

  const { data: existing, isLoading: loadingExisting } = useQuery({
    queryKey: isEdit ? ['products', Number(id)] : ['products-new'],
    queryFn: () => productsApi.show(Number(id!)).then(r => r.data.data),
    enabled: isEdit,
  })

  useEffect(() => {
    if (existing) {
      setCategoryId(existing.category_id)
      setName(existing.name)
      setSku(existing.sku ?? '')
      setUnit(existing.unit ?? '')
      setWholesaleThreshold(String(parseQty(existing.wholesale_threshold)))
      setWholesalePrice(existing.wholesale_price)
      setRetailPrice(existing.retail_price)
      setIsActive(existing.is_active)
      setMeasure(existing.measure ?? 'piece')
      setPackName(existing.pack_name ?? '')
      setPackSize(existing.pack_size ? String(existing.pack_size) : '')
      setPackPrice(existing.pack_price ?? '')
      setBrand(existing.brand ?? '')
      setSpecification(existing.specification ?? '')
      setSize(existing.size ?? '')
      setUsage(existing.usage ?? 'both')
    }
  }, [existing])

  const mutation = useMutation({
    mutationFn: (data: ProductPayload) =>
      isEdit ? productsApi.update(Number(id!), data) : productsApi.create(data),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['products'] })
      qc.invalidateQueries({ queryKey: ['me'] })
      navigate('/products')
    },
    // e.g. plan_limit_reached when the plan's product limit is full
    onError: (err) => setError(apiErrorMessage(err, 'Failed to save product. Check all fields.')),
  })

  // Switching piece -> measure is allowed, but old quantities are then re-read in the new unit.
  const submit = (payload: ProductPayload) => {
    if (isEdit && existing && measuredProducts && measure !== existing.measure && existing.has_stock_history) {
      setPendingPayload(payload)
      return
    }
    mutation.mutate(payload)
  }

  /** Stationery details; the pack only with the price permission (its price is a price field). */
  const stationeryFields = (withPack: boolean): Partial<ProductPayload> | null | string => {
    if (!stationery) return {}
    const details = { brand: brand.trim() || null, specification: specification.trim() || null, size: size.trim() || null, usage }
    if (!withPack) return details
    const name = packName.trim()
    if (!name && packSize === '' && packPrice === '') return { ...details, pack_name: null, pack_size: null, pack_price: null }
    const sizeN = Number(packSize)
    const priceN = Number(packPrice)
    if (!name) return 'Enter the pack name (e.g. Ream, Box).'
    if (!Number.isInteger(sizeN) || sizeN < 2) return 'The pack must hold at least 2 units.'
    if (packPrice === '' || isNaN(priceN) || priceN < 0) return 'Enter a valid pack price.'
    return { ...details, pack_name: name, pack_size: sizeN, pack_price: priceN }
  }

  const handleSubmit = (e: React.FormEvent<HTMLFormElement>) => {
    e.preventDefault()
    if (!categoryId) { setError('Select a category.'); return }
    if (!canSetPrices) {
      if (!isEdit) { setError('Your role cannot set product prices, so it cannot add products.'); return }
      const extra = stationeryFields(false)
      if (typeof extra === 'string') { setError(extra); return }
      setError(null)
      submit({ category_id: Number(categoryId), name, sku: sku || undefined, unit: unit || undefined, measure: measuredProducts ? measure : undefined, is_active: isActive, ...extra })
      return
    }
    const retail = Number(retailPrice)
    // Hidden wholesale fields keep the saved value (edit) or follow the retail price (new).
    const wholesale = wholesaleTier || wholesalePrice !== '' ? Number(wholesalePrice) : retail
    if (isNaN(wholesale) || wholesale < 0) { setError('Enter a valid wholesale price.'); return }
    if (isNaN(retail) || retail < 0) { setError('Enter a valid retail price.'); return }
    const extra = stationeryFields(true)
    if (typeof extra === 'string') { setError(extra); return }
    setError(null)
    submit({
      category_id: Number(categoryId),
      name,
      sku: sku || undefined,
      unit: unit || undefined,
      measure: measuredProducts ? measure : undefined,
      // Without the wholesale module a new product takes the business default on the server.
      wholesale_threshold: wholesaleTier || isEdit ? (Number(wholesaleThreshold) || defaultThreshold) : undefined,
      wholesale_price: wholesale,
      retail_price: retail,
      is_active: isActive,
      ...extra,
    })
  }

  return (
    <form onSubmit={handleSubmit} className="mx-auto max-w-lg space-y-6">
      <h1 className="text-xl font-semibold text-gray-900">
        {isEdit ? 'Edit Product' : 'New Product'}
      </h1>

      {isEdit && loadingExisting && (
        <div className="text-sm text-gray-500">Loading…</div>
      )}

      <div>
        <label htmlFor="pf-category" className="block text-sm font-medium text-gray-700">Category</label>
        <div className="mt-1 flex gap-2">
          <select
            id="pf-category"
            value={categoryId}
            onChange={e => setCategoryId(Number(e.target.value))}
            required
            className="block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
          >
            <option value="">Select category…</option>
            {(categories ?? []).map(c => (
              <option key={c.id} value={c.id}>{c.name}</option>
            ))}
          </select>
          {canAddCategory && (
            <button
              type="button"
              onClick={() => { setAddingCategory(a => !a); setCategoryError(null) }}
              aria-label="Add a category"
              title="Add a category"
              aria-expanded={addingCategory}
              className="flex h-10 w-10 shrink-0 items-center justify-center rounded-md border border-gray-300 text-lg font-semibold text-primary-700 hover:bg-gray-50"
            >
              +
            </button>
          )}
        </div>
        {addingCategory && (
          <div className="mt-2 space-y-2 rounded-md border border-gray-200 bg-gray-50 p-3">
            <label htmlFor="pf-new-category" className="block text-xs font-medium text-gray-600">New category</label>
            <div className="flex gap-2">
              <input
                id="pf-new-category"
                type="text"
                autoFocus
                maxLength={100}
                value={newCategory}
                onChange={e => setNewCategory(e.target.value)}
                onKeyDown={e => { if (e.key === 'Enter') { e.preventDefault(); submitCategory() } }}
                placeholder="e.g. Hair oils"
                className="block w-full rounded-md border border-gray-300 h-9 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
              />
              <button
                type="button"
                onClick={submitCategory}
                disabled={createCategory.isPending}
                className="shrink-0 rounded-md bg-primary-600 px-3 h-9 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50"
              >
                {createCategory.isPending ? 'Adding…' : 'Add'}
              </button>
              <button
                type="button"
                onClick={() => { setAddingCategory(false); setNewCategory(''); setCategoryError(null) }}
                className="shrink-0 rounded-md border border-gray-300 px-3 h-9 text-sm hover:bg-white"
              >
                Cancel
              </button>
            </div>
            {categoryError && <p role="alert" className="text-xs text-red-600">{categoryError}</p>}
          </div>
        )}
      </div>

      <div>
        <label htmlFor="pf-name" className="block text-sm font-medium text-gray-700">Name</label>
        <input
          id="pf-name"
          type="text"
          required
          value={name}
          onChange={e => setName(e.target.value)}
          className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
        />
      </div>

      <div className="grid grid-cols-2 gap-4">
        <div>
          <label htmlFor="pf-sku" className="block text-sm font-medium text-gray-700">SKU (optional)</label>
          <input
            id="pf-sku"
            type="text"
            value={sku}
            onChange={e => setSku(e.target.value)}
            className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
          />
        </div>
        <div>
          <label htmlFor="pf-unit" className="block text-sm font-medium text-gray-700">Unit (optional)</label>
          <input
            id="pf-unit"
            type="text"
            placeholder="e.g. pcs, bottle"
            value={unit}
            onChange={e => setUnit(e.target.value)}
            className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
          />
        </div>
      </div>

      {measuredProducts && (
        <div>
          <label htmlFor="pf-measure" className="block text-sm font-medium text-gray-700">Sold by</label>
          <select
            id="pf-measure"
            value={measure}
            onChange={e => setMeasure(e.target.value as Measure)}
            className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
          >
            {MEASURE_OPTIONS.map(o => (
              <option
                key={o.value}
                value={o.value}
                disabled={o.value === 'piece' && existing?.measure !== 'piece' && !!existing?.has_fractional_history}
              >
                {o.label}
              </option>
            ))}
          </select>
          {existing?.measure !== 'piece' && existing?.has_fractional_history && (
            <p className="mt-1 text-xs text-gray-500">
              Piece is unavailable: this product has fractional quantities on record.
            </p>
          )}
        </div>
      )}

      {!canSetPrices && (
        <p className="rounded-md bg-warm-50 px-3 py-2 text-xs text-gray-600">
          {isEdit ? 'Your role cannot change prices; they stay as they are.' : 'Your role cannot set prices, so it cannot add products.'}
        </p>
      )}
      <div className={wholesaleTier ? 'grid grid-cols-3 gap-4' : 'grid grid-cols-1 gap-4'}>
        {wholesaleTier && <div>
          <label htmlFor="pf-wholesale" className="block text-sm font-medium text-gray-700">
            Wholesale Price (TZS)
          </label>
          <input
            id="pf-wholesale"
            disabled={!canSetPrices}
            type="number"
            min="0"
            required
            value={wholesalePrice}
            onChange={e => setWholesalePrice(e.target.value)}
            className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
          />
        </div>}
        <div>
          <label htmlFor="pf-retail" className="block text-sm font-medium text-gray-700">
            Retail Price (TZS)
          </label>
          <input
            id="pf-retail"
            disabled={!canSetPrices}
            type="number"
            min="0"
            required
            value={retailPrice}
            onChange={e => setRetailPrice(e.target.value)}
            className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
          />
        </div>
        {wholesaleTier && <div>
          <label htmlFor="pf-threshold" className="block text-sm font-medium text-gray-700">
            Wholesale qty threshold
          </label>
          <input
            id="pf-threshold"
            disabled={!canSetPrices}
            type="number"
            step={thresholdInput.step}
            min={thresholdInput.min}
            value={wholesaleThreshold}
            onChange={e => { setThresholdTouched(true); setWholesaleThreshold(e.target.value) }}
            className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
          />
        </div>}
      </div>

      {stationery && (
        <fieldset className="space-y-4 rounded-md border border-gray-200 p-4">
          <legend className="px-1 text-sm font-medium text-gray-700">Stationery details</legend>
          <div className="grid grid-cols-2 gap-4">
            <div>
              <label htmlFor="pf-brand" className="block text-sm font-medium text-gray-700">Brand (optional)</label>
              <input id="pf-brand" type="text" maxLength={60} value={brand} onChange={e => setBrand(e.target.value)} className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
            </div>
            <div>
              <label htmlFor="pf-size" className="block text-sm font-medium text-gray-700">Size (optional)</label>
              <input id="pf-size" type="text" maxLength={30} placeholder="e.g. A4" value={size} onChange={e => setSize(e.target.value)} className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
            </div>
          </div>
          <div className="grid grid-cols-2 gap-4">
            <div>
              <label htmlFor="pf-spec" className="block text-sm font-medium text-gray-700">Specification (optional)</label>
              <input id="pf-spec" type="text" maxLength={100} placeholder="e.g. 80 gsm" value={specification} onChange={e => setSpecification(e.target.value)} className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
            </div>
            <div>
              <label htmlFor="pf-usage" className="block text-sm font-medium text-gray-700">Used for</label>
              <select id="pf-usage" value={usage} onChange={e => setUsage(e.target.value as ProductUsage)} className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600">
                <option value="sale">Selling</option>
                <option value="service">Services (e.g. printing paper)</option>
                <option value="both">Both</option>
              </select>
            </div>
          </div>
          <div>
            <p className="text-sm font-medium text-gray-700">Pack (optional)</p>
            <p className="text-xs text-gray-500">Bought and sold as a whole too, e.g. a ream of 500 sheets. Stock is kept in single units.</p>
            <div className="mt-2 grid grid-cols-3 gap-4">
              <div>
                <label htmlFor="pf-pack-name" className="block text-xs font-medium text-gray-600">Pack name</label>
                <input id="pf-pack-name" type="text" maxLength={30} placeholder="e.g. Ream" disabled={!canSetPrices} value={packName} onChange={e => setPackName(e.target.value)} className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
              </div>
              <div>
                <label htmlFor="pf-pack-size" className="block text-xs font-medium text-gray-600">Units per pack</label>
                <input id="pf-pack-size" type="number" min={2} step={1} disabled={!canSetPrices} value={packSize} onChange={e => setPackSize(e.target.value)} className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
              </div>
              <div>
                <label htmlFor="pf-pack-price" className="block text-xs font-medium text-gray-600">Pack price (TZS)</label>
                <input id="pf-pack-price" type="number" min={0} disabled={!canSetPrices} value={packPrice} onChange={e => setPackPrice(e.target.value)} className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
              </div>
            </div>
          </div>
        </fieldset>
      )}

      <div className="flex items-center gap-3">
        <input
          id="pf-active"
          type="checkbox"
          checked={isActive}
          onChange={e => setIsActive(e.target.checked)}
          className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-600"
        />
        <label htmlFor="pf-active" className="text-sm font-medium text-gray-700">Active</label>
      </div>

      {error && (
        <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>
      )}

      <div className="flex gap-3">
        <button
          type="button"
          onClick={() => navigate('/products')}
          className="rounded-md border border-gray-200 px-4 h-10 text-sm hover:bg-gray-50"
        >
          Cancel
        </button>
        <button
          type="submit"
          disabled={mutation.isPending || (!isEdit && !canSetPrices)}
          className="rounded-md bg-primary-600 px-6 h-10 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50"
        >
          {mutation.isPending ? 'Saving…' : isEdit ? 'Save Changes' : 'Create Product'}
        </button>
      </div>

      {pendingPayload && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-black/30"
          role="dialog"
          aria-modal="true"
          aria-label="Change how this product is sold"
        >
          <div className="w-full max-w-sm space-y-4 rounded-lg bg-white p-6 shadow-lg">
            <h2 className="text-sm font-semibold text-gray-900">Change how this product is sold?</h2>
            <p className="text-sm text-gray-600">
              Existing quantities of this product will be read as {measure === 'piece' ? 'pieces' : measureSuffix(measure)}.
            </p>
            <div className="flex gap-3">
              <button
                type="button"
                onClick={() => setPendingPayload(null)}
                className="h-10 flex-1 rounded-md border border-gray-200 text-sm hover:bg-gray-50"
              >
                Back
              </button>
              <button
                type="button"
                onClick={() => { mutation.mutate(pendingPayload); setPendingPayload(null) }}
                className="h-10 flex-1 rounded-md bg-primary-600 text-sm font-medium text-white hover:bg-primary-700"
              >
                Confirm change
              </button>
            </div>
          </div>
        </div>
      )}
    </form>
  )
}
