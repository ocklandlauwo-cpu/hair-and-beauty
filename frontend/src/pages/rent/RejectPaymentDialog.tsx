import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Field, Modal, apiErrorMessage, inputClass, secondaryButton } from '@/components/platform/platformUi'
import { fieldErrorsOf, fmtMoney, rentApi, type RentPaymentRow } from '@/api/rent'

/** Rejects a pending payment (it stays listed and never counts); a reason is required. */
export default function RejectPaymentDialog({ payment, onClose }: { payment: RentPaymentRow; onClose: () => void }) {
  const qc = useQueryClient()
  const [reason, setReason] = useState('')
  const [fieldError, setFieldError] = useState<string | undefined>()
  const [error, setError] = useState<string | null>(null)

  const reject = useMutation({
    mutationFn: () => rentApi.rejectPayment(payment.id, reason.trim()),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['rent'] })
      toast.success('Payment rejected.')
      onClose()
    },
    onError: err => {
      const fe = fieldErrorsOf(err)
      if (fe?.reason) setFieldError(fe.reason)
      else setError(fe ? Object.values(fe)[0] : apiErrorMessage(err, 'Could not reject the payment.'))
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)
    if (!reason.trim()) { setFieldError('Say why this payment is rejected.'); return }
    setFieldError(undefined)
    reject.mutate()
  }

  return (
    <Modal title="Reject payment" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-gray-600">
          {fmtMoney(payment.amount)} from {payment.driver?.full_name ?? '—'} on {payment.paid_on}
          {payment.reference ? ` (ref ${payment.reference})` : ''}. It stays on record and never counts.
        </p>
        <Field id="rj-reason" label="Reason" error={fieldError}>
          <textarea id="rj-reason" rows={2} maxLength={500} value={reason} onChange={e => setReason(e.target.value)} className={inputClass} />
        </Field>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={reject.isPending} className="rounded-xl bg-red-600 px-4 h-10 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50">Reject payment</button>
        </div>
      </form>
    </Modal>
  )
}
