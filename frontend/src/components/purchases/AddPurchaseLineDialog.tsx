import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { purchasesApi, type AddPurchaseItemPayload } from '@/api/purchases'
import { productsApi, type Product } from '@/api/products'
import { Field, Modal, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { qtyError, qtyInputProps } from '@/lib/quantity'
import { correctionErrorMessage, reasonError, REASON_MAX, useInvalidateAfterCorrection } from './corrections'

type Errors = { product?: string; quantity?: string; unitCost?: string; reason?: string; form?: string }

/** Add a line to an existing purchase. The quantity goes into the store, as a normal purchase does. */
export default function AddPurchaseLineDialog({ purchaseId, onClose }: { purchaseId: number; onClose: () => void }) {
  const invalidate = useInvalidateAfterCorrection()
  const [search, setSearch] = useState('')
  const [product, setProduct] = useState<Product | null>(null)
  const [quantity, setQuantity] = useState('1')
  const [unitCost, setUnitCost] = useState('')
  const [batchNumber, setBatchNumber] = useState('')
  const [expiryDate, setExpiryDate] = useState('')
  const [reason, setReason] = useState('')
  const [errors, setErrors] = useState<Errors>({})

  const { data: products } = useQuery({
    queryKey: ['products', 'search', search],
    queryFn: () => productsApi.list({ search, per_page: 50 }).then((r) => r.data.data),
    enabled: search.trim().length >= 1 && !product,
  })

  const add = useMutation({
    mutationFn: (payload: AddPurchaseItemPayload) => purchasesApi.addItem(purchaseId, payload),
    onSuccess: () => {
      invalidate()
      toast.success('Line added to the purchase.')
      onClose()
    },
    onError: (err) => setErrors({ form: correctionErrorMessage(err, 'Could not add the line.') }),
  })

  const choose = (p: Product) => {
    setProduct(p)
    setSearch(p.name)
    setUnitCost(String(Number(p.latest_cost)))
  }

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const next: Errors = {}
    const c = Number(unitCost)
    if (!product) next.product = 'Choose a product'
    const qErr = qtyError(quantity, product?.measure ?? 'piece')
    if (qErr) next.quantity = qErr
    if (unitCost.trim() === '' || !Number.isFinite(c) || c < 0) next.unitCost = 'Unit cost must be 0 or more'
    const re = reasonError(reason)
    if (re) next.reason = re
    setErrors(next)
    if (Object.keys(next).length || !product) return

    const payload: AddPurchaseItemPayload = { product_id: product.id, quantity: Number(quantity.trim()), unit_cost: c, reason: reason.trim() }
    if (batchNumber.trim()) payload.batch_number = batchNumber.trim()
    if (expiryDate) payload.expiry_date = expiryDate
    add.mutate(payload)
  }

  return (
    <Modal title="Add line" onClose={onClose}>
      <form onSubmit={submit} noValidate className="space-y-4">
        <Field id="apl-product" label="Product" error={errors.product}>
          <input
            id="apl-product"
            type="text"
            autoComplete="off"
            placeholder="Search products…"
            value={search}
            onChange={(e) => { setSearch(e.target.value); setProduct(null) }}
            className={inputClass}
          />
          {!product && search.trim() && (products ?? []).length > 0 && (
            <ul className="max-h-40 overflow-y-auto rounded-lg border border-warm-200">
              {(products ?? []).map((p) => (
                <li key={p.id}>
                  <button type="button" onClick={() => choose(p)} className="w-full px-3 py-2 text-left text-sm hover:bg-warm-100">
                    {p.name}{p.sku ? ` (${p.sku})` : ''}
                  </button>
                </li>
              ))}
            </ul>
          )}
        </Field>
        <div className="grid grid-cols-2 gap-3">
          <Field id="apl-qty" label="Quantity" error={errors.quantity}>
            <input id="apl-qty" type="number" {...qtyInputProps(product?.measure ?? 'piece')} value={quantity} onChange={(e) => setQuantity(e.target.value)} className={inputClass} />
          </Field>
          <Field id="apl-cost" label="Unit cost (TZS)" error={errors.unitCost}>
            <input id="apl-cost" type="number" min={0} step="any" value={unitCost} onChange={(e) => setUnitCost(e.target.value)} className={inputClass} />
          </Field>
          <Field id="apl-batch" label="Batch number (optional)">
            <input id="apl-batch" type="text" maxLength={50} value={batchNumber} onChange={(e) => setBatchNumber(e.target.value)} className={inputClass} />
          </Field>
          <Field id="apl-expiry" label="Expiry date (optional)">
            <input id="apl-expiry" type="date" value={expiryDate} onChange={(e) => setExpiryDate(e.target.value)} className={inputClass} />
          </Field>
        </div>
        <Field id="apl-reason" label="Reason" error={errors.reason}>
          <textarea id="apl-reason" rows={3} maxLength={REASON_MAX} value={reason} onChange={(e) => setReason(e.target.value)} className={`${inputClass} h-auto py-2`} />
        </Field>
        {errors.form && <p role="alert" className="text-sm text-red-600">{errors.form}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={add.isPending} className={primaryButton}>
            {add.isPending ? 'Adding…' : 'Add line'}
          </button>
        </div>
      </form>
    </Modal>
  )
}
