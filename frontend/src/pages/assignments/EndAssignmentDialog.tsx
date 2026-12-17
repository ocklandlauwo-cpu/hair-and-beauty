import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { fleetApi, type AssignmentRow } from '@/api/fleet'
import HandoverFields, { mileageValue } from '@/components/fleet/HandoverFields'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton, todayStr } from '@/components/platform/platformUi'

export default function EndAssignmentDialog({ assignment, onClose }: { assignment: AssignmentRow; onClose: () => void }) {
  const qc = useQueryClient()
  const today = todayStr()
  const [endsOn, setEndsOn] = useState(today)
  const [reason, setReason] = useState('')
  const [mileage, setMileage] = useState('')
  const [condition, setCondition] = useState('')
  const minMileage = assignment.start_mileage ?? null
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)

  const end = useMutation({
    mutationFn: () => fleetApi.endAssignment(assignment.id, {
      ends_on: endsOn, reason: reason.trim(), end_mileage: mileageValue(mileage), end_condition: condition.trim() || null,
    }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['assignments'] })
      qc.invalidateQueries({ queryKey: ['vehicles'] })
      qc.invalidateQueries({ queryKey: ['drivers'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      toast.success('Assignment ended.')
      onClose()
    },
    onError: err => {
      const data = (err as { response?: { data?: { errors?: Record<string, string[]> } } })?.response?.data
      if (data?.errors) {
        setFieldErrors(Object.fromEntries(Object.entries(data.errors).map(([k, v]) => [k, v[0]])))
        setError(null)
      } else {
        setError(apiErrorMessage(err, 'Could not end the assignment.'))
      }
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setFieldErrors({}); setError(null)
    if (reason.trim() === '') { setFieldErrors({ reason: 'Enter the reason.' }); return }
    if (!endsOn || endsOn > today) { setFieldErrors({ ends_on: 'The end date cannot be in the future.' }); return }
    const m = mileageValue(mileage)
    if (m !== null && (!(m >= 0) || (minMileage !== null && m < minMileage))) {
      setFieldErrors({ end_mileage: minMileage !== null ? `The return mileage cannot be below the handover mileage (${minMileage.toLocaleString('en-US')} km).` : 'Enter the mileage in km (0 or more).' })
      return
    }
    end.mutate()
  }

  return (
    <Modal title="End assignment" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-gray-700">{assignment.driver?.full_name ?? 'Driver'} · {assignment.vehicle?.plate_number ?? 'vehicle'}</p>
        <Field id="ea-date" label="End date" error={fieldErrors.ends_on}>
          <input id="ea-date" type="date" value={endsOn} min={assignment.starts_on?.slice(0, 10)} max={today} onChange={e => setEndsOn(e.target.value)} className={inputClass} />
        </Field>
        <Field id="ea-reason" label="Reason" error={fieldErrors.reason}>
          <textarea id="ea-reason" rows={3} maxLength={255} value={reason} onChange={e => setReason(e.target.value)} className="block w-full rounded-lg border border-warm-200 px-3 py-2 text-sm" />
        </Field>
        <HandoverFields
          idPrefix="ea-return" when="end" mileage={mileage} condition={condition}
          onMileage={setMileage} onCondition={setCondition} errors={fieldErrors} minMileage={minMileage}
        />
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={end.isPending} className={primaryButton}>End assignment</button>
        </div>
      </form>
    </Modal>
  )
}
