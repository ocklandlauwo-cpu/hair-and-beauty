import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { fleetApi } from '@/api/fleet'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton, todayStr } from '@/components/platform/platformUi'
import type { PaginatedResponse } from '@/types'
import { usePermissions } from '@/hooks/usePermissions'
import HandoverFields, { mileageValue } from '@/components/fleet/HandoverFields'
import RentTermsFields, { EMPTY_RENT_TERMS, depositOf, toRentTermsInput, validateRentTerms, type RentTermsValue } from '@/pages/rent/RentTermsFields'

const MAX_PAGES = 20

/** The list endpoints have a fixed page size (50), so walk the pages (bounded) to build a complete pick list. */
async function allPages<T>(fetchPage: (page: number) => Promise<PaginatedResponse<T>>): Promise<T[]> {
  const first = await fetchPage(1)
  const rows = [...first.data]
  for (let p = 2; p <= Math.min(first.meta.last_page, MAX_PAGES); p++) rows.push(...(await fetchPage(p)).data)
  return rows
}

export default function AssignDialog({ onClose }: { onClose: () => void }) {
  const qc = useQueryClient()
  const today = todayStr()
  const [vehicleId, setVehicleId] = useState('')
  const [driverId, setDriverId] = useState('')
  const [startsOn, setStartsOn] = useState(today)
  const [mileage, setMileage] = useState('')
  const [condition, setCondition] = useState('')
  // Rent: users who may set rent must set it with the assignment; others never send it.
  const withRent = usePermissions().can('rent.manage')
  const [rent, setRent] = useState<RentTermsValue>(EMPTY_RENT_TERMS)
  const [rentStart, setRentStart] = useState('') // '' = same as the assignment start
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)

  const { data: vehicles } = useQuery({
    queryKey: ['vehicles', 'pick-available'],
    queryFn: () => allPages(page => fleetApi.listVehicles({ status: 'available', page }).then(r => r.data)),
  })
  const { data: drivers } = useQuery({
    queryKey: ['drivers', 'pick-free'],
    queryFn: async () => (await allPages(page => fleetApi.listDrivers({ status: 'active', page }).then(r => r.data))).filter(d => d.current_vehicle === null),
  })

  const assign = useMutation({
    mutationFn: () => fleetApi.assign({
      vehicle_id: Number(vehicleId), driver_id: Number(driverId), starts_on: startsOn,
      start_mileage: mileageValue(mileage), start_condition: condition.trim() || null,
      ...(withRent ? { rent: { ...toRentTermsInput(rent), starts_on: rentStart || startsOn, deposit_amount: depositOf(rent) } } : {}),
    }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['assignments'] })
      qc.invalidateQueries({ queryKey: ['vehicles'] })
      qc.invalidateQueries({ queryKey: ['drivers'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      qc.invalidateQueries({ queryKey: ['rent'] })
      toast.success('Driver assigned.')
      onClose()
    },
    onError: err => {
      const data = (err as { response?: { data?: { errors?: Record<string, string[]> } } })?.response?.data
      if (data?.errors) {
        setFieldErrors(Object.fromEntries(Object.entries(data.errors).map(([k, v]) => [k, v[0]])))
        setError(null)
      } else {
        setError(apiErrorMessage(err, 'Could not assign the driver.'))
      }
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setFieldErrors({}); setError(null)
    if (!vehicleId) { setFieldErrors({ vehicle_id: 'Select a vehicle.' }); return }
    if (!driverId) { setFieldErrors({ driver_id: 'Select a driver.' }); return }
    if (!startsOn || startsOn > today) { setFieldErrors({ starts_on: 'The start date cannot be in the future.' }); return }
    if (mileage.trim() !== '' && !(Number(mileage) >= 0)) { setFieldErrors({ start_mileage: 'Enter the mileage in km (0 or more).' }); return }
    if (withRent) {
      const errs = Object.fromEntries(Object.entries(validateRentTerms(rent)).map(([k, v]) => [`rent.${k}`, v]))
      const rs = rentStart || startsOn
      if (rs < startsOn || rs > today) errs['rent.starts_on'] = 'The rent start must be between the assignment start and today.'
      if (Object.keys(errs).length) { setFieldErrors(errs); return }
    }
    assign.mutate()
  }

  return (
    <Modal title="Assign driver" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <Field id="as-vehicle" label="Vehicle" error={fieldErrors.vehicle_id}>
          <select id="as-vehicle" value={vehicleId} onChange={e => setVehicleId(e.target.value)} className={inputClass}>
            <option value="">Select…</option>
            {(vehicles ?? []).map(v => <option key={v.id} value={v.id}>{v.plate_number}</option>)}
          </select>
        </Field>
        <Field id="as-driver" label="Driver" error={fieldErrors.driver_id}>
          <select id="as-driver" value={driverId} onChange={e => setDriverId(e.target.value)} className={inputClass}>
            <option value="">Select…</option>
            {(drivers ?? []).map(d => <option key={d.id} value={d.id}>{d.full_name}</option>)}
          </select>
        </Field>
        <Field id="as-start" label="Start date" error={fieldErrors.starts_on}>
          <input id="as-start" type="date" value={startsOn} max={today} onChange={e => setStartsOn(e.target.value)} className={inputClass} />
        </Field>
        <HandoverFields
          idPrefix="as-handover" when="start" mileage={mileage} condition={condition}
          onMileage={setMileage} onCondition={setCondition} errors={fieldErrors}
        />
        {withRent && (
          <fieldset className="space-y-3 rounded-xl border border-warm-200 p-3">
            <legend className="px-1 text-sm font-semibold text-gray-900">Rent</legend>
            <Field id="as-rent-start" label="Rent starts on" error={fieldErrors['rent.starts_on']}>
              <input id="as-rent-start" type="date" value={rentStart || startsOn} min={startsOn} max={today} onChange={e => setRentStart(e.target.value)} className={inputClass} />
            </Field>
            <RentTermsFields
              idPrefix="as-rent" value={rent} onChange={setRent} showKind
              errors={Object.fromEntries(Object.entries(fieldErrors).filter(([k]) => k.startsWith('rent.')).map(([k, v]) => [k.slice(5), v]))}
            />
            {fieldErrors.rent && <p className="text-xs text-red-600">{fieldErrors.rent}</p>}
          </fieldset>
        )}
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={assign.isPending} className={primaryButton}>Assign</button>
        </div>
      </form>
    </Modal>
  )
}
