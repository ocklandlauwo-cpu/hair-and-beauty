import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { fleetApi, type Guarantor, type GuarantorInput } from '@/api/fleet'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'

const orNull = (s: string) => (s.trim() === '' ? null : s.trim())

/** Add (no `guarantor`) or edit a driver's guarantor. */
export default function GuarantorDialog({ driverId, guarantor, onClose }: { driverId: number; guarantor?: Guarantor; onClose: () => void }) {
  const qc = useQueryClient()
  const [form, setForm] = useState({
    full_name: guarantor?.full_name ?? '', phone: guarantor?.phone ?? '', national_id: guarantor?.national_id ?? '',
    relationship: guarantor?.relationship ?? '', address: guarantor?.address ?? '', occupation: guarantor?.occupation ?? '', notes: guarantor?.notes ?? '',
  })
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)
  const set = (k: keyof typeof form) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => setForm(f => ({ ...f, [k]: e.target.value }))

  const save = useMutation({
    mutationFn: (data: GuarantorInput) => (guarantor ? fleetApi.updateGuarantor(guarantor.id, data) : fleetApi.createGuarantor(driverId, data)),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['drivers', driverId] })
      toast.success('Guarantor saved.')
      onClose()
    },
    onError: err => {
      const data = (err as { response?: { data?: { errors?: Record<string, string[]> } } })?.response?.data
      if (data?.errors) {
        setFieldErrors(Object.fromEntries(Object.entries(data.errors).map(([k, v]) => [k, v[0]])))
        setError(null)
      } else {
        setError(apiErrorMessage(err, 'Could not save the guarantor.'))
      }
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setFieldErrors({}); setError(null)
    if (!form.full_name.trim()) { setFieldErrors({ full_name: 'Enter the full name.' }); return }
    if (!form.phone.trim()) { setFieldErrors({ phone: 'Enter the phone number.' }); return }
    save.mutate({
      full_name: form.full_name.trim(), phone: form.phone.trim(), national_id: orNull(form.national_id),
      relationship: orNull(form.relationship), address: orNull(form.address), occupation: orNull(form.occupation), notes: orNull(form.notes),
    })
  }

  const text = (k: keyof typeof form, label: string, props: React.InputHTMLAttributes<HTMLInputElement> = {}) => (
    <Field id={`gf-${k}`} label={label} error={fieldErrors[k]}>
      <input id={`gf-${k}`} value={form[k]} onChange={set(k)} className={inputClass} {...props} />
    </Field>
  )

  return (
    <Modal title={guarantor ? 'Edit guarantor' : 'Add guarantor'} onClose={onClose}>
      <form onSubmit={submit} className="space-y-3">
        {text('full_name', 'Full name')}
        {text('phone', 'Phone', { type: 'tel' })}
        {text('national_id', 'NIDA number')}
        {text('relationship', 'Relationship')}
        {text('address', 'Address')}
        {text('occupation', 'Occupation')}
        <Field id="gf-notes" label="Notes" error={fieldErrors.notes}>
          <textarea id="gf-notes" rows={2} value={form.notes} onChange={set('notes')} className="block w-full rounded-lg border border-warm-200 px-3 py-2 text-sm" />
        </Field>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>Save guarantor</button>
        </div>
      </form>
    </Modal>
  )
}
