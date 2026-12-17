import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { fleetApi, type DriverStatus, type Guarantor } from '@/api/fleet'
import Badge from '@/components/ui/Badge'
import DocumentsPanel from '@/components/fleet/DocumentsPanel'
import { readingText } from '@/components/fleet/HandoverFields'
import RentCard from '@/components/fleet/RentCard'
import DriverPortalCard from '@/components/fleet/DriverPortalCard'
import { DRIVER_STATUS, DRIVER_STATUSES } from '@/components/fleet/driverStatus'
import { Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'
import GuarantorDialog from './GuarantorDialog'

const day = (s: string | null) => (s ? s.slice(0, 10) : '—')

function Detail({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div>
      <dt className="text-xs text-gray-500">{label}</dt>
      <dd className="text-sm text-gray-900">{value || '—'}</dd>
    </div>
  )
}

export default function DriverDetailPage() {
  const { id } = useParams<{ id: string }>()
  const driverId = Number(id)
  const navigate = useNavigate()
  const qc = useQueryClient()
  const { can } = usePermissions()
  const canManage = can('drivers.manage')
  const [statusError, setStatusError] = useState<string | null>(null)
  const [guarantorDialog, setGuarantorDialog] = useState<{ guarantor?: Guarantor } | null>(null)
  const [removing, setRemoving] = useState<Guarantor | null>(null)
  const [deleteOpen, setDeleteOpen] = useState(false)

  const { data: d, isLoading, isError } = useQuery({
    queryKey: ['drivers', driverId],
    queryFn: () => fleetApi.getDriver(driverId).then(r => r.data.data),
  })

  const changeStatus = useMutation({
    // The update endpoint validates the whole record, so the required fields travel with the status.
    mutationFn: (status: DriverStatus) => fleetApi.updateDriver(driverId, { full_name: d!.full_name, phone: d!.phone, status }),
    onSuccess: () => {
      setStatusError(null)
      qc.invalidateQueries({ queryKey: ['drivers'] })
      toast.success('Status changed.')
    },
    onError: err => setStatusError(apiErrorMessage(err, 'Could not change the status.')),
  })

  const removeGuarantor = useMutation({
    mutationFn: (g: Guarantor) => fleetApi.deleteGuarantor(g.id),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['drivers', driverId] })
      toast.success('Guarantor removed.')
      setRemoving(null)
    },
    onError: err => { setRemoving(null); toast.error(apiErrorMessage(err, 'Could not remove the guarantor.')) },
  })

  const removeDriver = useMutation({
    mutationFn: () => fleetApi.deleteDriver(driverId),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['drivers'] })
      toast.success('Driver deleted.')
      navigate('/drivers')
    },
    onError: err => { setDeleteOpen(false); toast.error(apiErrorMessage(err, 'Could not delete the driver.')) },
  })

  if (isLoading) return <p className="text-sm text-gray-400">Loading…</p>
  if (isError || !d) return <p className="text-sm text-red-600">Driver not found.</p>

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-3">
          <h1 className="text-xl font-semibold text-gray-900">{d.full_name}</h1>
          <Badge variant={DRIVER_STATUS[d.status].variant}>{DRIVER_STATUS[d.status].label}</Badge>
        </div>
        {canManage && (
          <div className="flex flex-wrap items-center gap-2">
            <select
              aria-label="Driver status"
              value={d.status}
              disabled={changeStatus.isPending}
              onChange={e => { setStatusError(null); changeStatus.mutate(e.target.value as DriverStatus) }}
              className={`${inputClass} !w-auto`}
            >
              {DRIVER_STATUSES.map(s => <option key={s} value={s}>{DRIVER_STATUS[s].label}</option>)}
            </select>
            <Link to={`/drivers/${d.id}/edit`} className={`${secondaryButton} inline-flex items-center`}>Edit</Link>
            <button type="button" onClick={() => setDeleteOpen(true)} className="rounded-xl border border-red-200 px-4 h-10 text-sm font-medium text-red-600 hover:bg-red-50">Delete</button>
          </div>
        )}
      </div>
      {statusError && <p role="alert" className="text-sm text-red-600">{statusError}</p>}

      <section className="rounded-2xl border border-warm-200 bg-white p-4">
        <dl className="grid gap-4 sm:grid-cols-3">
          <Detail label="Phone" value={d.phone} />
          <Detail label="NIDA number" value={d.national_id} />
          <Detail label="Date of birth" value={d.date_of_birth ? day(d.date_of_birth) : null} />
          <Detail label="Licence number" value={d.licence_number} />
          <Detail label="Licence class" value={d.licence_class} />
          <Detail label="Licence expiry" value={d.licence_expiry ? day(d.licence_expiry) : null} />
          <Detail label="Address" value={d.address} />
          <Detail label="Emergency contact" value={[d.emergency_contact_name, d.emergency_contact_phone].filter(Boolean).join(' · ')} />
          <Detail
            label="Current vehicle"
            value={d.current_vehicle ? <Link to={`/fleet/${d.current_vehicle.id}`} className="text-primary-700 hover:underline">{d.current_vehicle.plate_number}</Link> : null}
          />
          <Detail label="Notes" value={d.notes} />
        </dl>
      </section>

      <DocumentsPanel ownerType="driver" ownerId={d.id} canEdit={canManage} />

      <section className="rounded-2xl border border-warm-200 bg-white p-4">
        <div className="mb-2 flex items-center justify-between">
          <h2 className="text-sm font-semibold text-gray-900">Guarantors</h2>
          {canManage && <button type="button" onClick={() => setGuarantorDialog({})} className={secondaryButton}>Add guarantor</button>}
        </div>
        {d.guarantors.length === 0 ? <p className="text-sm text-gray-400">No guarantors yet.</p> : (
          <ul className="space-y-4">
            {d.guarantors.map(g => (
              <li key={g.id} className="space-y-2 rounded-xl border border-warm-100 p-3">
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div className="text-sm">
                    <p className="font-medium text-gray-900">{g.full_name}</p>
                    <p className="text-gray-600">{[g.phone, g.relationship, g.occupation].filter(Boolean).join(' · ')}</p>
                    {g.national_id && <p className="text-gray-500">NIDA: {g.national_id}</p>}
                    {g.address && <p className="text-gray-500">{g.address}</p>}
                  </div>
                  {canManage && (
                    <div className="flex gap-2">
                      <button type="button" aria-label={`Edit ${g.full_name}`} onClick={() => setGuarantorDialog({ guarantor: g })} className={secondaryButton}>Edit</button>
                      <button type="button" aria-label={`Remove ${g.full_name}`} onClick={() => setRemoving(g)} className="rounded-xl border border-red-200 px-4 h-10 text-sm font-medium text-red-600 hover:bg-red-50">Remove</button>
                    </div>
                  )}
                </div>
                <DocumentsPanel ownerType="guarantor" ownerId={g.id} canEdit={canManage} />
              </li>
            ))}
          </ul>
        )}
      </section>

      <RentCard driverId={d.id} />

      <DriverPortalCard driver={d} />

      <section className="rounded-2xl border border-warm-200 bg-white p-4">
        <h2 className="mb-2 text-sm font-semibold text-gray-900">Assignment history</h2>
        {d.assignments.length === 0 ? <p className="text-sm text-gray-400">No assignments yet.</p> : (
          <ul className="divide-y divide-warm-100 text-sm">
            {d.assignments.map(a => (
              <li key={a.id} className="flex flex-wrap justify-between gap-2 py-2">
                {a.vehicle ? <Link to={`/fleet/${a.vehicle.id}`} className="text-primary-700 hover:underline">{a.vehicle.plate_number}</Link> : <span>—</span>}
                <span className="text-gray-600">{day(a.starts_on)} to {a.ends_on ? day(a.ends_on) : 'present'}{a.end_reason ? ` (${a.end_reason})` : ''}</span>
                {(readingText(a.start_mileage, a.start_condition) || readingText(a.end_mileage, a.end_condition)) && (
                  <span className="w-full text-xs text-gray-500">
                    {readingText(a.start_mileage, a.start_condition) && <>Handover: {readingText(a.start_mileage, a.start_condition)}</>}
                    {readingText(a.start_mileage, a.start_condition) && readingText(a.end_mileage, a.end_condition) && ' — '}
                    {readingText(a.end_mileage, a.end_condition) && <>Return: {readingText(a.end_mileage, a.end_condition)}</>}
                  </span>
                )}
              </li>
            ))}
          </ul>
        )}
      </section>

      {guarantorDialog && <GuarantorDialog driverId={d.id} guarantor={guarantorDialog.guarantor} onClose={() => setGuarantorDialog(null)} />}
      {removing && (
        <Modal title="Remove guarantor" onClose={() => setRemoving(null)}>
          <p className="text-sm text-gray-700">Remove {removing.full_name}? Their documents are removed too.</p>
          <div className="mt-4 flex justify-end gap-2">
            <button type="button" onClick={() => setRemoving(null)} className={secondaryButton}>Cancel</button>
            <button type="button" disabled={removeGuarantor.isPending} onClick={() => removeGuarantor.mutate(removing)} className={primaryButton}>Confirm remove</button>
          </div>
        </Modal>
      )}
      {deleteOpen && (
        <Modal title="Delete driver" onClose={() => setDeleteOpen(false)}>
          <p className="text-sm text-gray-700">Delete {d.full_name}? This cannot be undone. A driver who has been assigned to a vehicle cannot be deleted.</p>
          <div className="mt-4 flex justify-end gap-2">
            <button type="button" onClick={() => setDeleteOpen(false)} className={secondaryButton}>Cancel</button>
            <button type="button" disabled={removeDriver.isPending} onClick={() => removeDriver.mutate()} className={primaryButton}>Confirm delete</button>
          </div>
        </Modal>
      )}
    </div>
  )
}
