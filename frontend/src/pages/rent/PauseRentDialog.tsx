import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'
import { SUSPENSION_REASONS, darToday, fieldErrorsOf, rentApi, type SuspensionReason } from '@/api/rent'

export const SUSPENSION_WAITS = 'This request will wait for approval before rent pauses.'

/** Requests a rent suspension (V4): reason and dates; approved at once for a suspensions.approve holder. */
export default function PauseRentDialog({ agreementId, startsOn, onClose }: { agreementId: number; startsOn: string; onClose: () => void }) {
  const qc = useQueryClient()
  const { can } = usePermissions()
  const today = darToday()
  const [reason, setReason] = useState<SuspensionReason | ''>('')
  const [from, setFrom] = useState(today)
  const [to, setTo] = useState(today)
  const [notes, setNotes] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)

  const save = useMutation({
    mutationFn: () => rentApi.createSuspension(agreementId, { reason: reason as SuspensionReason, starts_on: from, ends_on: to, notes: notes.trim() || null }),
    onSuccess: res => {
      qc.invalidateQueries({ queryKey: ['rent'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      toast.success(res.data.data.status === 'approved' ? 'Rent paused for those days.' : 'Suspension requested. It is waiting for approval.')
      onClose()
    },
    onError: err => {
      const fe = fieldErrorsOf(err)
      if (fe && (fe.starts_on || fe.ends_on || fe.reason || fe.notes)) { setErrors(fe); setError(null) } else setError(fe ? Object.values(fe)[0] : apiErrorMessage(err, 'Could not save the suspension.'))
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)
    const errs: Record<string, string> = {}
    if (!reason) errs.reason = 'Choose a reason.'
    if (!from) errs.starts_on = 'Choose the first day.'
    else if (from < startsOn) errs.starts_on = `The suspension cannot start before the rent agreement (${startsOn}).`
    if (!to) errs.ends_on = 'Choose the last day.'
    else if (from && to < from) errs.ends_on = 'The last day cannot be before the first day.'
    setErrors(errs)
    if (Object.keys(errs).length === 0) save.mutate()
  }

  return (
    <Modal title="Pause rent" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-gray-600">No rent is due for these days. Rent owed from before stays owed.</p>
        <Field id="ps-reason" label="Reason" error={errors.reason}>
          <select id="ps-reason" value={reason} onChange={e => setReason(e.target.value as SuspensionReason)} className={inputClass}>
            <option value="">Select…</option>
            {SUSPENSION_REASONS.map(r => <option key={r.value} value={r.value}>{r.label}</option>)}
          </select>
        </Field>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field id="ps-from" label="First day" error={errors.starts_on}>
            <input id="ps-from" type="date" value={from} min={startsOn} onChange={e => setFrom(e.target.value)} className={inputClass} />
          </Field>
          <Field id="ps-to" label="Last day" error={errors.ends_on}>
            <input id="ps-to" type="date" value={to} min={from || startsOn} onChange={e => setTo(e.target.value)} className={inputClass} />
          </Field>
        </div>
        <Field id="ps-notes" label="Notes or evidence (optional)" error={errors.notes}>
          <textarea id="ps-notes" rows={2} maxLength={500} value={notes} onChange={e => setNotes(e.target.value)} className={inputClass} />
        </Field>
        {!can('suspensions.approve') && <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{SUSPENSION_WAITS}</p>}
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>Pause rent</button>
        </div>
      </form>
    </Modal>
  )
}
