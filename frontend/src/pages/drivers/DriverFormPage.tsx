import { useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { fleetApi, type DriverInput } from '@/api/fleet'
import { Field, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'

type Form = {
  full_name: string; phone: string; national_id: string; licence_number: string; licence_class: string; licence_expiry: string
  date_of_birth: string; address: string; emergency_contact_name: string; emergency_contact_phone: string; notes: string
}
const EMPTY: Form = {
  full_name: '', phone: '', national_id: '', licence_number: '', licence_class: '', licence_expiry: '',
  date_of_birth: '', address: '', emergency_contact_name: '', emergency_contact_phone: '', notes: '',
}

const orNull = (s: string) => (s.trim() === '' ? null : s.trim())

export default function DriverFormPage() {
  const { id } = useParams<{ id?: string }>()
  const isEdit = !!id
  const navigate = useNavigate()
  const qc = useQueryClient()
  const [form, setForm] = useState<Form>(EMPTY)
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)
  const [existingId, setExistingId] = useState<number | null>(null)
  const set = (k: keyof Form) => (e: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) =>
    setForm(f => ({ ...f, [k]: e.target.value }))

  const { data: existing } = useQuery({
    queryKey: ['drivers', Number(id)],
    queryFn: () => fleetApi.getDriver(Number(id)).then(r => r.data.data),
    enabled: isEdit,
  })

  useEffect(() => {
    if (!existing) return
    setForm({
      full_name: existing.full_name, phone: existing.phone ?? '', national_id: existing.national_id ?? '',
      licence_number: existing.licence_number ?? '', licence_class: existing.licence_class ?? '',
      licence_expiry: existing.licence_expiry?.slice(0, 10) ?? '', date_of_birth: existing.date_of_birth?.slice(0, 10) ?? '',
      address: existing.address ?? '', emergency_contact_name: existing.emergency_contact_name ?? '',
      emergency_contact_phone: existing.emergency_contact_phone ?? '', notes: existing.notes ?? '',
    })
  }, [existing])

  const save = useMutation({
    mutationFn: (data: DriverInput) => (isEdit ? fleetApi.updateDriver(Number(id), data) : fleetApi.createDriver(data)),
    onSuccess: res => {
      qc.invalidateQueries({ queryKey: ['drivers'] })
      toast.success('Driver saved.')
      navigate(`/drivers/${isEdit ? id : res.data.data.id}`)
    },
    onError: err => {
      const data = (err as { response?: { data?: { errors?: Record<string, string[]>; existing_driver_id?: number | null } } })?.response?.data
      setExistingId(data?.existing_driver_id ?? null)
      if (data?.errors) {
        setFieldErrors(Object.fromEntries(Object.entries(data.errors).map(([k, v]) => [k, v[0]])))
        setError(null)
      } else {
        setError(apiErrorMessage(err, 'Could not save the driver.'))
      }
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setFieldErrors({}); setError(null); setExistingId(null)
    if (!form.full_name.trim()) { setFieldErrors({ full_name: 'Enter the driver’s full name.' }); return }
    if (!form.phone.trim()) { setFieldErrors({ phone: 'Enter the phone number.' }); return }
    save.mutate({
      full_name: form.full_name.trim(), phone: form.phone.trim(), national_id: orNull(form.national_id),
      licence_number: orNull(form.licence_number), licence_class: orNull(form.licence_class),
      licence_expiry: orNull(form.licence_expiry), date_of_birth: orNull(form.date_of_birth), address: orNull(form.address),
      emergency_contact_name: orNull(form.emergency_contact_name), emergency_contact_phone: orNull(form.emergency_contact_phone),
      notes: orNull(form.notes),
    })
  }

  const text = (k: keyof Form, label: string, props: React.InputHTMLAttributes<HTMLInputElement> = {}) => (
    <Field id={`df-${k}`} label={label} error={fieldErrors[k]}>
      <input id={`df-${k}`} value={form[k]} onChange={set(k)} className={inputClass} {...props} />
    </Field>
  )

  return (
    <form onSubmit={submit} className="max-w-2xl space-y-4">
      <h1 className="text-xl font-semibold text-gray-900">{isEdit ? 'Edit driver' : 'Add driver'}</h1>
      <div className="grid gap-4 sm:grid-cols-2">
        {text('full_name', 'Full name')}
        {text('phone', 'Phone', { type: 'tel' })}
        {text('national_id', 'NIDA number')}
        {text('date_of_birth', 'Date of birth', { type: 'date' })}
        {text('licence_number', 'Licence number')}
        {text('licence_class', 'Licence class')}
        {text('licence_expiry', 'Licence expiry', { type: 'date' })}
        {text('address', 'Address')}
        {text('emergency_contact_name', 'Emergency contact name')}
        {text('emergency_contact_phone', 'Emergency contact phone', { type: 'tel' })}
      </div>
      <Field id="df-notes" label="Notes" error={fieldErrors.notes}>
        <textarea id="df-notes" rows={3} value={form.notes} onChange={set('notes')} className="block w-full rounded-lg border border-warm-200 px-3 py-2 text-sm" />
      </Field>
      {existingId && (
        <p className="text-sm">
          <Link to={`/drivers/${existingId}`} className="font-medium text-primary-700 hover:underline">Open existing driver</Link>
        </p>
      )}
      {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
      <div className="flex gap-2">
        <button type="submit" disabled={save.isPending} className={primaryButton}>Save driver</button>
        <Link to={isEdit ? `/drivers/${id}` : '/drivers'} className={`${secondaryButton} inline-flex items-center`}>Cancel</Link>
      </div>
    </form>
  )
}
