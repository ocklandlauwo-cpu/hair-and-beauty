import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod/v4'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from './platformUi'
import { useEntryMutation } from './useEntryMutation'

const schema = z.object({
  days: z.string().regex(/^\d+$/, 'Enter a whole number of days').refine((v) => Number(v) >= 1 && Number(v) <= 366, 'Between 1 and 366 days'),
  reason: z.string().trim().min(1, 'Reason is required').max(1000),
})
type FormValues = z.infer<typeof schema>

/** Free extension: N days counted by the server from the later of the current end + 1 and today. */
export default function AddDaysDialog({ businessId, onClose }: { businessId: number; onClose: () => void }) {
  const [serverError, setServerError] = useState<string | null>(null)
  const { register, handleSubmit, formState: { errors } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { days: '', reason: '' },
  })
  const save = useEntryMutation(businessId, {
    success: 'Days added.',
    onDone: onClose,
    onError: (err) => setServerError(apiErrorMessage(err, 'Could not add days.')),
  })

  return (
    <Modal title="Add days" onClose={onClose}>
      <form
        noValidate
        onSubmit={handleSubmit((v) => { setServerError(null); save.mutate({ type: 'extension', days: Number(v.days), note: v.reason.trim() }) })}
        className="space-y-4"
      >
        <Field id="ad-days" label="Days" error={errors.days?.message}>
          <input id="ad-days" type="number" min={1} max={366} {...register('days')} className={inputClass} />
        </Field>
        <Field id="ad-reason" label="Reason" error={errors.reason?.message}>
          <textarea id="ad-reason" rows={3} {...register('reason')} className={`${inputClass} h-auto py-2`} />
        </Field>
        <p className="text-xs text-gray-500">Days are added after the current end date, or from today if it has passed.</p>
        {serverError && <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{serverError}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>{save.isPending ? 'Saving…' : 'Save'}</button>
        </div>
      </form>
    </Modal>
  )
}
