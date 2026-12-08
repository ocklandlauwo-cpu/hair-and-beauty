import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { purchasesApi, type Availability, type PurchaseItem, type UpdatePurchaseItemPayload } from '@/api/purchases'
import { Field, Modal, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import StockTakeBackStep from './StockTakeBackStep'
import {
  correctionErrorMessage, isStaleStockError, reasonError, REASON_MAX, takeBackStatus, toAllocations, useInvalidateAfterCorrection,
  type TakeBackValue,
} from './corrections'
import { fromMilli, qtyError, qtyInputProps, toMilli } from '@/lib/quantity'

/** Edit a purchase line's quantity or unit cost. A reduction may need stock taken back from shops. */
export default function EditPurchaseLineDialog({ purchaseId, item, onClose }: { purchaseId: number; item: PurchaseItem; onClose: () => void }) {
  const invalidate = useInvalidateAfterCorrection()
  const measure = item.measure ?? 'piece'
  const [quantity, setQuantity] = useState(String(fromMilli(toMilli(item.quantity))))
  const [unitCost, setUnitCost] = useState(String(Number(item.unit_cost)))
  const [reason, setReason] = useState('')
  const [errors, setErrors] = useState<{ quantity?: string; unitCost?: string; reason?: string; form?: string }>({})
  const [checking, setChecking] = useState(false)
  const [availability, setAvailability] = useState<Availability | null>(null)
  const [takeBack, setTakeBack] = useState<TakeBackValue>({})

  const save = useMutation({
    mutationFn: (payload: UpdatePurchaseItemPayload) => purchasesApi.updateItem(purchaseId, item.id, payload),
    onSuccess: () => {
      invalidate()
      toast.success('Purchase line updated.')
      onClose()
    },
    onError: async (err) => {
      setErrors({ form: correctionErrorMessage(err, 'Could not update the line.', measure) })
      const remove = fromMilli(toMilli(item.quantity) - toMilli(quantity))
      if (!isStaleStockError(err) || remove <= 0) return
      // The stock moved since it was checked: show fresh figures and ask again.
      try {
        const a = (await purchasesApi.availability(purchaseId, item.id, remove)).data.data
        setTakeBack({})
        setAvailability(a)
      } catch { /* keep the error shown */ }
    },
  })

  const basePayload = (): UpdatePurchaseItemPayload => {
    const payload: UpdatePurchaseItemPayload = { reason: reason.trim() }
    if (toMilli(quantity) !== toMilli(item.quantity)) payload.quantity = Number(quantity.trim())
    if (Number(unitCost) !== Number(item.unit_cost)) payload.unit_cost = Number(unitCost)
    return payload
  }

  const submit = async (e: React.FormEvent) => {
    e.preventDefault()
    const next: typeof errors = {}
    const c = Number(unitCost)
    const qErr = qtyError(quantity, measure)
    if (qErr) next.quantity = qErr
    if (unitCost.trim() === '' || !Number.isFinite(c) || c < 0) next.unitCost = 'Unit cost must be 0 or more'
    const re = reasonError(reason)
    if (re) next.reason = re
    if (!next.quantity && !next.unitCost && toMilli(quantity) === toMilli(item.quantity) && c === Number(item.unit_cost)) {
      next.form = 'Change the quantity or the unit cost.'
    }
    setErrors(next)
    if (Object.keys(next).length) return

    const removeMilli = toMilli(item.quantity) - toMilli(quantity)
    if (removeMilli > 0) {
      setChecking(true)
      try {
        const a = (await purchasesApi.availability(purchaseId, item.id, fromMilli(removeMilli))).data.data
        if (!a.needs_allocation && toMilli(a.removable) >= toMilli(a.required)) {
          save.mutate(basePayload())
        } else {
          setTakeBack({})
          setAvailability(a)
        }
      } catch (err) {
        setErrors({ form: correctionErrorMessage(err, 'Could not check stock.') })
      } finally {
        setChecking(false)
      }
      return
    }
    save.mutate(basePayload())
  }

  const confirm = () => {
    const allocations = toAllocations(takeBack)
    save.mutate(allocations.length ? { ...basePayload(), allocations } : basePayload())
  }

  return (
    <Modal title={`Edit line — ${item.product_name}`} onClose={onClose}>
      {availability ? (
        <div className="space-y-4">
          <StockTakeBackStep availability={availability} value={takeBack} onChange={setTakeBack} measure={measure} />
          {errors.form && <p role="alert" className="text-sm text-red-600">{errors.form}</p>}
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setAvailability(null)} className={secondaryButton}>Back</button>
            <button
              type="button"
              onClick={confirm}
              disabled={!takeBackStatus(availability, takeBack).valid || save.isPending}
              className={primaryButton}
            >
              {save.isPending ? 'Saving…' : 'Confirm'}
            </button>
          </div>
        </div>
      ) : (
        <form onSubmit={submit} noValidate className="space-y-4">
          <div className="grid grid-cols-2 gap-3">
            <Field id="epl-qty" label="Quantity" error={errors.quantity}>
              <input id="epl-qty" type="number" {...qtyInputProps(measure)} value={quantity} onChange={(e) => setQuantity(e.target.value)} className={inputClass} />
            </Field>
            <Field id="epl-cost" label="Unit cost (TZS)" error={errors.unitCost}>
              <input id="epl-cost" type="number" min={0} step="any" value={unitCost} onChange={(e) => setUnitCost(e.target.value)} className={inputClass} />
            </Field>
          </div>
          <Field id="epl-reason" label="Reason" error={errors.reason}>
            <textarea id="epl-reason" rows={3} maxLength={REASON_MAX} value={reason} onChange={(e) => setReason(e.target.value)} className={`${inputClass} h-auto py-2`} />
          </Field>
          {errors.form && <p role="alert" className="text-sm text-red-600">{errors.form}</p>}
          <div className="flex justify-end gap-2">
            <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
            <button type="submit" disabled={checking || save.isPending} className={primaryButton}>
              {checking ? 'Checking stock…' : save.isPending ? 'Saving…' : 'Save'}
            </button>
          </div>
        </form>
      )}
    </Modal>
  )
}
