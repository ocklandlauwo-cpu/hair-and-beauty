import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { fleetApi, type VehicleRow } from '@/api/fleet'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { darToday, fieldErrorsOf, rentApi } from '@/api/rent'
import type { PaginatedResponse } from '@/types'

async function allPages<T>(fetchPage: (page: number) => Promise<PaginatedResponse<T>>): Promise<T[]> {
  const first = await fetchPage(1)
  const rest = await Promise.all(Array.from({ length: Math.max(0, first.meta.last_page - 1) }, (_, i) => fetchPage(i + 2)))
  return [first, ...rest].flatMap(p => p.data)
}

/** Moves the driver to another available vehicle under the same agreement (V4); rent and arrears carry on. */
export default function ReplaceVehicleDialog({ agreementId, currentPlate, earliest, onClose }: {
  agreementId: number; currentPlate: string; earliest: string; onClose: () => void
}) {
  const qc = useQueryClient()
  const today = darToday()
  const [vehicleId, setVehicleId] = useState('')
  const [changedOn, setChangedOn] = useState(today)
  const [reason, setReason] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)

  const { data: vehicles } = useQuery({
    queryKey: ['vehicles', 'pick-available'],
    queryFn: () => allPages(page => fleetApi.listVehicles({ status: 'available', page }).then(r => r.data)),
  })

  const save = useMutation({
    mutationFn: () => rentApi.replaceVehicle(agreementId, { vehicle_id: Number(vehicleId), changed_on: changedOn, reason: reason.trim() }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['rent'] })
      qc.invalidateQueries({ queryKey: ['vehicles'] })
      qc.invalidateQueries({ queryKey: ['assignments'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      toast.success('Vehicle replaced. The rent agreement continues.')
      onClose()
    },
    onError: err => {
      const fe = fieldErrorsOf(err)
      if (fe && (fe.vehicle_id || fe.changed_on || fe.reason)) { setErrors(fe); setError(null) } else setError(fe ? Object.values(fe)[0] : apiErrorMessage(err, 'Could not replace the vehicle.'))
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)
    const errs: Record<string, string> = {}
    if (!vehicleId) errs.vehicle_id = 'Choose the new vehicle.'
    if (!changedOn || changedOn > today) errs.changed_on = 'The change date cannot be in the future.'
    else if (changedOn < earliest) errs.changed_on = `The change date cannot be before ${earliest}.`
    if (!reason.trim()) errs.reason = 'Say why the vehicle is being replaced.'
    setErrors(errs)
    if (Object.keys(errs).length === 0) save.mutate()
  }

  return (
    <Modal title="Replace vehicle" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-gray-600">
          The driver moves from {currentPlate} to another vehicle. The rent, payments and anything owed stay on this agreement.
        </p>
        <Field id="rv-vehicle" label="New vehicle" error={errors.vehicle_id}>
          <select id="rv-vehicle" value={vehicleId} onChange={e => setVehicleId(e.target.value)} className={inputClass}>
            <option value="">Select…</option>
            {(vehicles ?? []).map((v: VehicleRow) => (
              <option key={v.id} value={v.id}>{v.plate_number}{v.type ? ` · ${v.type.name}` : ''}</option>
            ))}
          </select>
        </Field>
        <Field id="rv-date" label="From" error={errors.changed_on}>
          <input id="rv-date" type="date" value={changedOn} min={earliest} max={today} onChange={e => setChangedOn(e.target.value)} className={inputClass} />
        </Field>
        <Field id="rv-reason" label="Reason" error={errors.reason}>
          <textarea id="rv-reason" rows={2} maxLength={500} value={reason} onChange={e => setReason(e.target.value)} className={inputClass} />
        </Field>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>Replace vehicle</button>
        </div>
      </form>
    </Modal>
  )
}
