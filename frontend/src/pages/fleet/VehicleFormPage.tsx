import { useEffect, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { fleetApi, type VehicleInput } from '@/api/fleet'
import { Field, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'

const normalisePlate = (v: string) => v.replace(/\s+/g, '').toUpperCase()

type Form = {
  vehicle_type_id: string; plate_number: string; make: string; model: string; year: string; colour: string
  chassis_number: string; engine_number: string; purchase_date: string; purchase_cost: string; notes: string
}
const EMPTY: Form = {
  vehicle_type_id: '', plate_number: '', make: '', model: '', year: '', colour: '',
  chassis_number: '', engine_number: '', purchase_date: '', purchase_cost: '', notes: '',
}

const orNull = (s: string) => (s.trim() === '' ? null : s.trim())

export default function VehicleFormPage() {
  const { id } = useParams<{ id?: string }>()
  const isEdit = !!id
  const navigate = useNavigate()
  const qc = useQueryClient()
  const [form, setForm] = useState<Form>(EMPTY)
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)
  const set = (k: keyof Form) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) =>
    setForm(f => ({ ...f, [k]: e.target.value }))

  const { data: types } = useQuery({ queryKey: ['vehicle-types'], queryFn: () => fleetApi.listVehicleTypes().then(r => r.data.data) })
  const { data: existing } = useQuery({
    queryKey: ['vehicles', Number(id)],
    queryFn: () => fleetApi.getVehicle(Number(id)).then(r => r.data.data),
    enabled: isEdit,
  })

  useEffect(() => {
    if (!existing) return
    setForm({
      vehicle_type_id: String(existing.vehicle_type_id), plate_number: existing.plate_number, make: existing.make ?? '', model: existing.model ?? '',
      year: existing.year ? String(existing.year) : '', colour: existing.colour ?? '', chassis_number: existing.chassis_number ?? '',
      engine_number: existing.engine_number ?? '', purchase_date: existing.purchase_date?.slice(0, 10) ?? '',
      purchase_cost: existing.purchase_cost !== null && existing.purchase_cost !== undefined ? String(existing.purchase_cost) : '', notes: existing.notes ?? '',
    })
  }, [existing])

  const save = useMutation({
    mutationFn: (data: VehicleInput) => (isEdit ? fleetApi.updateVehicle(Number(id), data) : fleetApi.createVehicle(data)),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['vehicles'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      qc.invalidateQueries({ queryKey: ['me'] })
      toast.success('Vehicle saved.')
      navigate(isEdit ? `/fleet/${id}` : '/fleet')
    },
    onError: err => {
      const data = (err as { response?: { data?: { errors?: Record<string, string[]> } } })?.response?.data
      if (data?.errors) {
        setFieldErrors(Object.fromEntries(Object.entries(data.errors).map(([k, v]) => [k, v[0]])))
        setError(null)
      } else {
        setError(apiErrorMessage(err, 'Could not save the vehicle.'))
      }
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setFieldErrors({}); setError(null)
    if (!form.vehicle_type_id) { setFieldErrors({ vehicle_type_id: 'Select a vehicle type.' }); return }
    if (!form.plate_number.trim()) { setFieldErrors({ plate_number: 'Enter the plate number.' }); return }
    save.mutate({
      vehicle_type_id: Number(form.vehicle_type_id),
      plate_number: normalisePlate(form.plate_number),
      make: orNull(form.make), model: orNull(form.model),
      year: form.year.trim() === '' ? null : Number(form.year),
      colour: orNull(form.colour), chassis_number: orNull(form.chassis_number), engine_number: orNull(form.engine_number),
      purchase_date: orNull(form.purchase_date),
      purchase_cost: form.purchase_cost.trim() === '' ? null : Number(form.purchase_cost),
      notes: orNull(form.notes),
    })
  }

  const text = (k: keyof Form, label: string, props: React.InputHTMLAttributes<HTMLInputElement> = {}) => (
    <Field id={`vf-${k}`} label={label} error={fieldErrors[k]}>
      <input id={`vf-${k}`} value={form[k]} onChange={set(k)} className={inputClass} {...props} />
    </Field>
  )

  return (
    <form onSubmit={submit} className="max-w-2xl space-y-4">
      <h1 className="text-xl font-semibold text-gray-900">{isEdit ? 'Edit vehicle' : 'Add vehicle'}</h1>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field id="vf-vehicle_type_id" label="Vehicle type" error={fieldErrors.vehicle_type_id}>
          <select id="vf-vehicle_type_id" value={form.vehicle_type_id} onChange={set('vehicle_type_id')} className={inputClass}>
            <option value="">Select…</option>
            {(types ?? []).filter(t => t.is_active || String(t.id) === form.vehicle_type_id).map(t => <option key={t.id} value={t.id}>{t.name}</option>)}
          </select>
        </Field>
        {text('plate_number', 'Plate number', { onBlur: () => setForm(f => ({ ...f, plate_number: normalisePlate(f.plate_number) })) })}
        {text('make', 'Make')}
        {text('model', 'Model')}
        {text('year', 'Year', { type: 'number', min: 1900 })}
        {text('colour', 'Colour')}
        {text('chassis_number', 'Chassis number')}
        {text('engine_number', 'Engine number')}
        {text('purchase_date', 'Purchase date', { type: 'date' })}
        {text('purchase_cost', 'Purchase cost (TZS)', { type: 'number', min: 0, step: '0.01' })}
      </div>
      <Field id="vf-notes" label="Notes" error={fieldErrors.notes}>
        <textarea id="vf-notes" rows={3} value={form.notes} onChange={set('notes')} className="block w-full rounded-lg border border-warm-200 px-3 py-2 text-sm" />
      </Field>
      {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
      <div className="flex gap-2">
        <button type="submit" disabled={save.isPending} className={primaryButton}>Save vehicle</button>
        <Link to={isEdit ? `/fleet/${id}` : '/fleet'} className={`${secondaryButton} inline-flex items-center`}>Cancel</Link>
      </div>
    </form>
  )
}
