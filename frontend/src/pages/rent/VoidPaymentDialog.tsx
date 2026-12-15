import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Field, Modal, apiErrorMessage, inputClass, secondaryButton } from '@/components/platform/platformUi'
import { fieldErrorsOf, fmtMoney, rentApi, type RentPaymentRow } from '@/api/rent'

/** Voids a payment (it stays listed, struck through); a reason is required. */
export default function VoidPaymentDialog({ payment, onClose }: { payment: RentPaymentRow; onClose: () => void }) {
  const qc = useQueryClient()
  const [reason, setReason] = useState('')
  const [fieldError, setFieldError] = useState<string | undefined>()
  const [error, setError] = useState<string | null>(null)

  const voidIt = useMutation({
    mutationFn: () => rentApi.voidPayment(payment.id, reason.trim()),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['rent'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      toast.success('Payment voided.')
      onClose()
    },
    onError: err => {
      const fe = fieldErrorsOf(err)
      if (fe?.reason) setFieldError(fe.reason)
      else setError(fe ? Object.values(fe)[0] : apiErrorMessage(err, 'Could not void the payment.'))
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)
    if (!reason.trim()) { setFieldError('Say why this payment is being voided.'); return }
    setFieldError(undefined)
    voidIt.mutate()
  }

  return (
    <Modal title="Void payment" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-gray-600">
          {fmtMoney(payment.amount)} paid on {payment.paid_on}{payment.reference ? ` (ref ${payment.reference})` : ''}. It stays on record, marked as void.
        </p>
        <Field id="vp-reason" label="Reason" error={fieldError}>
          <textarea id="vp-reason" rows={2} maxLength={500} value={reason} onChange={e => setReason(e.target.value)} className={inputClass} />
        </Field>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={voidIt.isPending} className="rounded-xl bg-red-600 px-4 h-10 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50">Void payment</button>
        </div>
      </form>
    </Modal>
  )
}
