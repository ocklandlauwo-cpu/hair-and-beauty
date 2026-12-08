import { useMemo, useState } from 'react'
import { useMutation, useQueries } from '@tanstack/react-query'
import { toast } from 'sonner'
import { purchasesApi, type Allocation, type DeletePurchasePayload, type PurchaseDetail } from '@/api/purchases'
import { Field, Modal, inputClass, secondaryButton } from '@/components/platform/platformUi'
import StockTakeBackStep from './StockTakeBackStep'
import {
  correctionErrorMessage, dangerButton, isStaleStockError, reasonError, REASON_MAX, takeBackStatus, toAllocations, useInvalidateAfterCorrection,
  type TakeBackValue,
} from './corrections'
import { fromMilli, toMilli, type Measure } from '@/lib/quantity'

/**
 * Delete a whole purchase: every product's quantity is taken back in one transaction on the server.
 * Stock is checked per product (all of its lines together); each product that needs shops to give
 * stock back gets its own take-back section. Allocations are sent keyed by product_id.
 */
export default function DeletePurchaseDialog({ purchase, onClose }: { purchase: PurchaseDetail; onClose: () => void }) {
  const invalidate = useInvalidateAfterCorrection()
  const [reason, setReason] = useState('')
  const [reasonErr, setReasonErr] = useState<string | null>(null)
  const [formErr, setFormErr] = useState<string | null>(null)
  const [takeBack, setTakeBack] = useState<Record<number, TakeBackValue>>({})

  // One entry per product: any of its lines (availability is by product) and the total to remove.
  const products = useMemo(() => {
    // Summed in integer thousandths: 0.1 + 0.2 kg must ask for exactly 0.3.
    const byProduct = new Map<number, { productId: number; name: string; itemId: number; measure?: Measure; milli: number }>()
    for (const i of purchase.items) {
      const p = byProduct.get(i.product_id)
      if (p) p.milli += toMilli(i.quantity)
      else byProduct.set(i.product_id, { productId: i.product_id, name: i.product_name, itemId: i.id, measure: i.measure, milli: toMilli(i.quantity) })
    }
    return [...byProduct.values()].map(({ milli, ...p }) => ({ ...p, quantity: fromMilli(milli) }))
  }, [purchase.items])

  const checks = useQueries({
    queries: products.map((p) => ({
      queryKey: ['purchase-availability', purchase.id, p.itemId, p.quantity],
      queryFn: () => purchasesApi.availability(purchase.id, p.itemId, p.quantity).then((r) => r.data.data),
      staleTime: 0,
      gcTime: 0,
    })),
  })

  const loading = checks.some((c) => c.isLoading)
  const failed = checks.find((c) => c.isError)
  const sections = products
    .map((p, i) => ({ product: p, availability: checks[i]?.data }))
    .filter((s) => s.availability && (s.availability.needs_allocation || toMilli(s.availability.removable) < toMilli(s.availability.required)))
  const ready = !loading && !failed
    && sections.every((s) => takeBackStatus(s.availability!, takeBack[s.product.productId] ?? {}).valid)

  const remove = useMutation({
    mutationFn: (payload: DeletePurchasePayload) => purchasesApi.deletePurchase(purchase.id, payload),
    onSuccess: () => {
      invalidate()
      toast.success('Purchase deleted.')
      onClose()
    },
    onError: (err) => {
      setFormErr(correctionErrorMessage(err, 'Could not delete the purchase.'))
      // The stock moved since it was checked: show fresh figures and ask again.
      if (isStaleStockError(err)) {
        setTakeBack({})
        checks.forEach((c) => void c.refetch())
      }
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const err = reasonError(reason)
    setReasonErr(err)
    if (err || !ready) return
    setFormErr(null)

    const allocations: Record<number, Allocation[]> = {}
    for (const s of sections) {
      const list = toAllocations(takeBack[s.product.productId] ?? {})
      if (list.length) allocations[s.product.productId] = list
    }
    remove.mutate(Object.keys(allocations).length ? { reason: reason.trim(), allocations } : { reason: reason.trim() })
  }

  return (
    <Modal title={`Delete purchase #${purchase.id}`} onClose={onClose}>
      <form onSubmit={submit} noValidate className="space-y-4">
        <p className="text-sm text-gray-600">
          All {purchase.items.length} line{purchase.items.length === 1 ? '' : 's'} will be removed from stock and the purchase hidden from the list.
          Its corrections history stays available under "Show deleted".
        </p>
        {loading && <p className="text-sm text-gray-400">Checking stock…</p>}
        {failed && <p role="alert" className="text-sm text-red-600">{correctionErrorMessage(failed.error, 'Could not check stock.')}</p>}
        {sections.map((s) => (
          <StockTakeBackStep
            key={s.product.productId}
            title={s.product.name}
            availability={s.availability!}
            measure={s.product.measure}
            value={takeBack[s.product.productId] ?? {}}
            onChange={(v) => setTakeBack((prev) => ({ ...prev, [s.product.productId]: v }))}
          />
        ))}
        <Field id="dp-reason" label="Reason" error={reasonErr ?? undefined}>
          <textarea id="dp-reason" rows={3} maxLength={REASON_MAX} value={reason} onChange={(e) => setReason(e.target.value)} className={`${inputClass} h-auto py-2`} />
        </Field>
        {formErr && <p role="alert" className="text-sm text-red-600">{formErr}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={!ready || remove.isPending} className={dangerButton}>
            {remove.isPending ? 'Deleting…' : 'Delete purchase'}
          </button>
        </div>
      </form>
    </Modal>
  )
}
