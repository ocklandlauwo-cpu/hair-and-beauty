import { useEffect, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { darToday, fieldErrorsOf, rentApi, type RentAgreementDetail } from '@/api/rent'
import RentTermsFields, { EMPTY_RENT_TERMS, toRentTermsInput, validateRentTerms, type RentTermsValue } from './RentTermsFields'

/** A rent change from a date onwards. The server snaps weekly and monthly changes to the day after a due date; we show that date first. */
export default function ChangeRentDialog({ agreement, onClose }: { agreement: RentAgreementDetail; onClose: () => void }) {
  const qc = useQueryClient()
  const today = darToday()
  const current = agreement.current_term
  const [from, setFrom] = useState('')
  const [snapped, setSnapped] = useState<string | null>(null)
  const [terms, setTerms] = useState<RentTermsValue>({
    ...EMPTY_RENT_TERMS,
    frequency: current?.frequency ?? 'weekly',
    amount: current ? String(current.amount) : '',
    due_weekday: current?.due_weekday ? String(current.due_weekday) : '6',
    due_day: current?.due_day ? String(current.due_day) : '1',
    grace_days: String(current?.grace_days ?? 0),
    deposit_amount: '',
  })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    setSnapped(null)
    if (!from || from < today) return
    let stale = false
    rentApi.previewTerms(agreement.id, from)
      .then(r => { if (!stale) setSnapped(r.data.data.effective_from) })
      .catch(() => { /* the save shows the server's reason */ })
    return () => { stale = true }
  }, [agreement.id, from, today])

  const save = useMutation({
    mutationFn: () => rentApi.changeRent(agreement.id, { effective_from: from, ...toRentTermsInput(terms) }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['rent'] })
      toast.success('Rent change saved.')
      onClose()
    },
    onError: err => {
      const fe = fieldErrorsOf(err)
      if (fe) { setErrors(fe); setError(fe.agreement ?? null) } else setError(apiErrorMessage(err, 'Could not save the rent change.'))
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)
    const errs = validateRentTerms(terms, false)
    if (!from || from < today) errs.effective_from = 'Choose today or a later date.'
    setErrors(errs)
    if (Object.keys(errs).length === 0) save.mutate()
  }

  return (
    <Modal title="Change rent" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <Field id="cr-from" label="New rent from" error={errors.effective_from}>
          <input id="cr-from" type="date" value={from} min={today} onChange={e => setFrom(e.target.value)} className={inputClass} />
        </Field>
        {snapped && (
          <p className="rounded-lg bg-blue-50 px-3 py-2 text-sm text-blue-800">Takes effect on {snapped}</p>
        )}
        <RentTermsFields idPrefix="cr" value={terms} onChange={setTerms} errors={errors} showDeposit={false} />
        <p className="text-xs text-gray-500">To fix rent that was entered wrongly in the past, use Correct instead.</p>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>Save change</button>
        </div>
      </form>
    </Modal>
  )
}
