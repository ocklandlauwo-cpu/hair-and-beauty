import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { fieldErrorsOf } from '@/api/rent'

interface Props {
  title: string
  description?: React.ReactNode
  label: string
  confirmLabel: string
  /** Shown when the reason is left empty. */
  emptyError: string
  successMessage: string
  danger?: boolean
  /** Query keys refreshed after success (default: rent). */
  invalidate?: string[]
  submit: (reason: string) => Promise<unknown>
  onClose: () => void
}

/** A small "say why" dialog (reject / cancel / reopen): a required reason, then one API call. */
export default function ReasonDialog({ title, description, label, confirmLabel, emptyError, successMessage, danger, invalidate = ['rent'], submit, onClose }: Props) {
  const qc = useQueryClient()
  const [reason, setReason] = useState('')
  const [fieldError, setFieldError] = useState<string | undefined>()
  const [error, setError] = useState<string | null>(null)

  const run = useMutation({
    mutationFn: () => submit(reason.trim()),
    onSuccess: () => {
      invalidate.forEach(key => qc.invalidateQueries({ queryKey: [key] }))
      toast.success(successMessage)
      onClose()
    },
    onError: err => {
      const fe = fieldErrorsOf(err)
      setError(fe ? Object.values(fe)[0] : apiErrorMessage(err, 'Something went wrong.'))
    },
  })

  const onSubmit = (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)
    if (!reason.trim()) { setFieldError(emptyError); return }
    setFieldError(undefined)
    run.mutate()
  }

  const confirmClass = danger
    ? 'rounded-xl bg-red-600 px-4 h-10 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50'
    : primaryButton

  return (
    <Modal title={title} onClose={onClose}>
      <form onSubmit={onSubmit} className="space-y-4">
        {description && <p className="text-sm text-gray-600">{description}</p>}
        <Field id="rs-reason" label={label} error={fieldError}>
          <textarea id="rs-reason" rows={2} maxLength={500} value={reason} onChange={e => setReason(e.target.value)} className={inputClass} />
        </Field>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={run.isPending} className={confirmClass}>{confirmLabel}</button>
        </div>
      </form>
    </Modal>
  )
}
