import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { platformApi, type PlatformEntry } from '@/api/platform'
import { Field, Modal, apiErrorMessage, inputClass, secondaryButton } from './platformUi'
import { useInvalidateBusiness } from './useEntryMutation'

/** Entries are never edited or deleted: a mistake is voided with a reason and re-entered. */
export default function VoidEntryDialog({ businessId, entry, onClose }: { businessId: number; entry: PlatformEntry; onClose: () => void }) {
  const invalidate = useInvalidateBusiness(businessId)
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)

  const voidIt = useMutation({
    mutationFn: (r: string) => platformApi.voidEntry(entry.id, r),
    onSuccess: () => {
      invalidate()
      toast.success('Entry voided.')
      onClose()
    },
    onError: (err) => setError(apiErrorMessage(err, 'Could not void the entry.')),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const trimmed = reason.trim()
    if (!trimmed) { setError('Reason is required'); return }
    setError(null)
    voidIt.mutate(trimmed)
  }

  return (
    <Modal title="Void entry" onClose={onClose}>
      <form onSubmit={submit} noValidate className="space-y-4">
        <p className="text-sm text-gray-600">The entry stays in the history, struck through, and no longer counts towards access or revenue.</p>
        <Field id="ve-reason" label="Reason" error={error ?? undefined}>
          <textarea id="ve-reason" rows={3} maxLength={1000} value={reason} onChange={(e) => setReason(e.target.value)} className={`${inputClass} h-auto py-2`} />
        </Field>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button
            type="submit"
            disabled={voidIt.isPending}
            className="rounded-xl bg-red-600 px-4 h-10 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50"
          >
            {voidIt.isPending ? 'Voiding…' : 'Void entry'}
          </button>
        </div>
      </form>
    </Modal>
  )
}
