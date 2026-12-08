import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { purchasesApi, type DeletePurchaseItemPayload, type PurchaseItem } from '@/api/purchases'
import { Field, Modal, inputClass, secondaryButton } from '@/components/platform/platformUi'
import StockTakeBackStep from './StockTakeBackStep'
import {
  correctionErrorMessage, dangerButton, isStaleStockError, reasonError, REASON_MAX, takeBackStatus, toAllocations, useInvalidateAfterCorrection,
  type TakeBackValue,
} from './corrections'
import { formatQty, parseQty, toMilli } from '@/lib/quantity'

/**
 * Delete one purchase line; its quantity is taken back from the store, then from chosen shops.
 * The last remaining line can't be deleted on its own: the admin is sent to Delete purchase instead.
 */
export default function DeletePurchaseLineDialog({
  purchaseId, item, isLastLine, onClose, onDeletePurchase,
}: {
  purchaseId: number
  item: PurchaseItem
  isLastLine: boolean
  onClose: () => void
  onDeletePurchase: () => void
}) {
  const invalidate = useInvalidateAfterCorrection()
  const [reason, setReason] = useState('')
  const [reasonErr, setReasonErr] = useState<string | null>(null)
  const [formErr, setFormErr] = useState<string | null>(null)
  const [takeBack, setTakeBack] = useState<TakeBackValue>({})

  const availability = useQuery({
    queryKey: ['purchase-availability', purchaseId, item.id, item.quantity],
    queryFn: () => purchasesApi.availability(purchaseId, item.id, parseQty(item.quantity)).then((r) => r.data.data),
    enabled: !isLastLine,
    staleTime: 0,
    gcTime: 0,
  })

  const remove = useMutation({
    mutationFn: (payload: DeletePurchaseItemPayload) => purchasesApi.deleteItem(purchaseId, item.id, payload),
    onSuccess: () => {
      invalidate()
      toast.success('Purchase line deleted.')
      onClose()
    },
    onError: (err) => {
      setFormErr(correctionErrorMessage(err, 'Could not delete the line.', item.measure))
      // The stock moved since it was checked: show fresh figures and ask again.
      if (isStaleStockError(err)) {
        setTakeBack({})
        void availability.refetch()
      }
    },
  })

  const title = `Delete line — ${item.product_name}`

  if (isLastLine) {
    return (
      <Modal title={title} onClose={onClose}>
        <div className="space-y-4">
          <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
            This is the only line — delete the whole purchase instead
          </p>
          <div className="flex justify-end gap-2">
            <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
            <button type="button" onClick={onDeletePurchase} className={dangerButton}>Delete purchase</button>
          </div>
        </div>
      </Modal>
    )
  }

  const a = availability.data
  const needsStep = !!a && (a.needs_allocation || toMilli(a.removable) < toMilli(a.required))
  const ready = !!a && (!needsStep || takeBackStatus(a, takeBack).valid)

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const err = reasonError(reason)
    setReasonErr(err)
    if (err || !ready) return
    setFormErr(null)
    const allocations = needsStep ? toAllocations(takeBack) : []
    remove.mutate(allocations.length ? { reason: reason.trim(), allocations } : { reason: reason.trim() })
  }

  return (
    <Modal title={title} onClose={onClose}>
      <form onSubmit={submit} noValidate className="space-y-4">
        <p className="text-sm text-gray-600">
          {formatQty(item.quantity, item.measure)} × {item.product_name} will be removed from stock. The purchase stays; this line is recorded in its corrections.
        </p>
        {availability.isLoading && <p className="text-sm text-gray-400">Checking stock…</p>}
        {availability.isError && (
          <p role="alert" className="text-sm text-red-600">{correctionErrorMessage(availability.error, 'Could not check stock.')}</p>
        )}
        {a && needsStep && <StockTakeBackStep availability={a} value={takeBack} onChange={setTakeBack} measure={item.measure} />}
        <Field id="dpl-reason" label="Reason" error={reasonErr ?? undefined}>
          <textarea id="dpl-reason" rows={3} maxLength={REASON_MAX} value={reason} onChange={(e) => setReason(e.target.value)} className={`${inputClass} h-auto py-2`} />
        </Field>
        {formErr && <p role="alert" className="text-sm text-red-600">{formErr}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={!ready || remove.isPending} className={dangerButton}>
            {remove.isPending ? 'Deleting…' : 'Delete line'}
          </button>
        </div>
      </form>
    </Modal>
  )
}
