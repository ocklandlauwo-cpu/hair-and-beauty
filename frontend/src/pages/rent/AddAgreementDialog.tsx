import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { darToday, fieldErrorsOf, rentApi, type AssignmentWithoutAgreement } from '@/api/rent'
import RentTermsFields, { EMPTY_RENT_TERMS, depositOf, toRentTermsInput, validateRentTerms, type RentTermsValue } from './RentTermsFields'

/** Adds a rent agreement to an open assignment that has none (e.g. one made before rent existed). */
export default function AddAgreementDialog({ assignment, onClose }: { assignment: AssignmentWithoutAgreement; onClose: () => void }) {
  const qc = useQueryClient()
  const today = darToday()
  const [startsOn, setStartsOn] = useState(assignment.starts_on)
  const [terms, setTerms] = useState<RentTermsValue>(EMPTY_RENT_TERMS)
  const [notes, setNotes] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)

  const create = useMutation({
    mutationFn: () => rentApi.createAgreement({
      vehicle_assignment_id: assignment.assignment_id,
      starts_on: startsOn,
      ...toRentTermsInput(terms),
      deposit_amount: depositOf(terms),
      notes: notes.trim() || null,
    }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['rent'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      toast.success('Rent agreement added.')
      onClose()
    },
    onError: err => {
      const fe = fieldErrorsOf(err)
      if (fe) { setErrors(fe); setError(fe.vehicle_assignment_id ?? null) } else setError(apiErrorMessage(err, 'Could not add the agreement.'))
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)
    const errs = validateRentTerms(terms)
    if (!startsOn || startsOn < assignment.starts_on || startsOn > today) errs.starts_on = 'The rent start must be between the assignment start and today.'
    setErrors(errs)
    if (Object.keys(errs).length === 0) create.mutate()
  }

  return (
    <Modal title="Add rent agreement" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-gray-600">
          {assignment.driver?.full_name ?? '—'} · {assignment.vehicle?.plate_number ?? '—'} · assigned since {assignment.starts_on}
        </p>
        <Field id="ag-start" label="Rent starts on" error={errors.starts_on}>
          <input id="ag-start" type="date" value={startsOn} min={assignment.starts_on} max={today} onChange={e => setStartsOn(e.target.value)} className={inputClass} />
        </Field>
        <RentTermsFields idPrefix="ag" value={terms} onChange={setTerms} errors={errors} showKind />
        <Field id="ag-notes" label="Notes (optional)" error={errors.notes}>
          <textarea id="ag-notes" rows={2} value={notes} onChange={e => setNotes(e.target.value)} className={inputClass} />
        </Field>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={create.isPending} className={primaryButton}>Add agreement</button>
        </div>
      </form>
    </Modal>
  )
}
