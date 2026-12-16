import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { fleetApi, type VehicleStatus } from '@/api/fleet'
import { VEHICLE_STATUS, VEHICLE_STATUSES } from '@/components/fleet/StatusBadge'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'

/** `assigned` is set only by assignments, so it is never offered here. */
const OFFERED = VEHICLE_STATUSES.filter(s => s !== 'assigned' && s !== 'transferred')

export default function VehicleStatusDialog({ vehicleId, current, onClose }: { vehicleId: number; current: VehicleStatus; onClose: () => void }) {
  const qc = useQueryClient()
  const [status, setStatus] = useState<VehicleStatus>(OFFERED.find(s => s !== current) ?? 'available')
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)

  const change = useMutation({
    mutationFn: () => fleetApi.changeVehicleStatus(vehicleId, { status, reason: reason.trim() === '' ? null : reason.trim() }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['vehicles'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      // Stolen / disposed end the vehicle's open assignment.
      qc.invalidateQueries({ queryKey: ['assignments'] })
      qc.invalidateQueries({ queryKey: ['drivers'] })
      qc.invalidateQueries({ queryKey: ['me'] })
      toast.success('Status changed.')
      onClose()
    },
    onError: err => setError(apiErrorMessage(err, 'Could not change the status.')),
  })

  return (
    <Modal title="Change status" onClose={onClose}>
      <form
        className="space-y-4"
        onSubmit={e => { e.preventDefault(); setError(null); change.mutate() }}
      >
        <Field id="vs-status" label="New status">
          <select id="vs-status" value={status} onChange={e => setStatus(e.target.value as VehicleStatus)} className={inputClass}>
            {OFFERED.map(s => <option key={s} value={s}>{VEHICLE_STATUS[s].label}</option>)}
          </select>
        </Field>
        <Field id="vs-reason" label="Reason (optional)">
          <textarea id="vs-reason" rows={3} value={reason} onChange={e => setReason(e.target.value)} className="block w-full rounded-lg border border-warm-200 px-3 py-2 text-sm" />
        </Field>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={change.isPending} className={primaryButton}>Change status</button>
        </div>
      </form>
    </Modal>
  )
}
