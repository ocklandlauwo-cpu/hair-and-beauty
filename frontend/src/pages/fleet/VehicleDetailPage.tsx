import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { fleetApi } from '@/api/fleet'
import StatusBadge from '@/components/fleet/StatusBadge'
import DocumentsPanel from '@/components/fleet/DocumentsPanel'
import { readingText } from '@/components/fleet/HandoverFields'
import RentCard from '@/components/fleet/RentCard'
import { Modal, apiErrorMessage, fmtTzs, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'
import VehicleStatusDialog from './VehicleStatusDialog'

const day = (s: string | null) => (s ? s.slice(0, 10) : '—')

function Detail({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div>
      <dt className="text-xs text-gray-500">{label}</dt>
      <dd className="text-sm text-gray-900">{value || '—'}</dd>
    </div>
  )
}

export default function VehicleDetailPage() {
  const { id } = useParams<{ id: string }>()
  const vehicleId = Number(id)
  const navigate = useNavigate()
  const qc = useQueryClient()
  const { can } = usePermissions()
  const canManage = can('fleet.manage')
  const [statusOpen, setStatusOpen] = useState(false)
  const [deleteOpen, setDeleteOpen] = useState(false)

  const { data: v, isLoading, isError } = useQuery({
    queryKey: ['vehicles', vehicleId],
    queryFn: () => fleetApi.getVehicle(vehicleId).then(r => r.data.data),
  })

  const remove = useMutation({
    mutationFn: () => fleetApi.deleteVehicle(vehicleId),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['vehicles'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      qc.invalidateQueries({ queryKey: ['me'] })
      toast.success('Vehicle deleted.')
      navigate('/fleet')
    },
    onError: err => { setDeleteOpen(false); toast.error(apiErrorMessage(err, 'Could not delete the vehicle.')) },
  })

  if (isLoading) return <p className="text-sm text-gray-400">Loading…</p>
  if (isError || !v) return <p className="text-sm text-red-600">Vehicle not found.</p>

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-3">
          <h1 className="text-xl font-semibold text-gray-900">{v.plate_number}</h1>
          <StatusBadge status={v.status} />
        </div>
        {canManage && (
          <div className="flex gap-2">
            {v.status !== 'transferred' && <button type="button" onClick={() => setStatusOpen(true)} className={secondaryButton}>Change status</button>}
            <Link to={`/fleet/${v.id}/edit`} className={`${secondaryButton} inline-flex items-center`}>Edit</Link>
            <button type="button" onClick={() => setDeleteOpen(true)} className="rounded-xl border border-red-200 px-4 h-10 text-sm font-medium text-red-600 hover:bg-red-50">Delete</button>
          </div>
        )}
      </div>

      <section className="rounded-2xl border border-warm-200 bg-white p-4">
        <dl className="grid gap-4 sm:grid-cols-3">
          <Detail label="Type" value={v.type?.name} />
          <Detail label="Make / Model" value={[v.make, v.model].filter(Boolean).join(' ')} />
          <Detail label="Year" value={v.year} />
          <Detail label="Colour" value={v.colour} />
          <Detail label="Chassis number" value={v.chassis_number} />
          <Detail label="Engine number" value={v.engine_number} />
          <Detail label="Purchase date" value={v.purchase_date ? day(v.purchase_date) : null} />
          <Detail label="Purchase cost" value={v.purchase_cost !== null && v.purchase_cost !== undefined ? fmtTzs(v.purchase_cost) : null} />
          <Detail
            label="Current driver"
            value={v.current_driver ? <Link to={`/drivers/${v.current_driver.id}`} className="text-primary-700 hover:underline">{v.current_driver.full_name}</Link> : null}
          />
          <Detail label="Notes" value={v.notes} />
        </dl>
      </section>

      <RentCard vehicleId={v.id} />
      <div className="flex flex-wrap gap-3 text-sm">
        <Link to={`/vehicle-expenses?vehicle_id=${v.id}`} className="text-primary-700 hover:underline">Expenses</Link>
        <Link to={`/incidents?vehicle_id=${v.id}`} className="text-primary-700 hover:underline">Incidents</Link>
        <Link to={`/reminders?vehicle_id=${v.id}`} className="text-primary-700 hover:underline">Reminders</Link>
      </div>

      <section className="rounded-2xl border border-warm-200 bg-white p-4">
        <h2 className="mb-2 text-sm font-semibold text-gray-900">Assignment history</h2>
        {v.assignments.length === 0 ? <p className="text-sm text-gray-400">No assignments yet.</p> : (
          <ul className="divide-y divide-warm-100 text-sm">
            {v.assignments.map(a => (
              <li key={a.id} className="flex flex-wrap justify-between gap-2 py-2">
                {a.driver ? <Link to={`/drivers/${a.driver.id}`} className="text-primary-700 hover:underline">{a.driver.full_name}</Link> : <span>—</span>}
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

      <section className="rounded-2xl border border-warm-200 bg-white p-4">
        <h2 className="mb-2 text-sm font-semibold text-gray-900">Status history</h2>
        {v.status_changes.length === 0 ? <p className="text-sm text-gray-400">No changes yet.</p> : (
          <ul className="divide-y divide-warm-100 text-sm">
            {v.status_changes.map(c => (
              <li key={c.id} className="flex flex-wrap justify-between gap-2 py-2">
                <span>{c.from_status ?? 'new'} to {c.to_status}{c.reason ? `: ${c.reason}` : ''}</span>
                <span className="text-gray-500">{c.changed_by?.name ?? '—'} · {day(c.created_at)}</span>
              </li>
            ))}
          </ul>
        )}
      </section>

      <DocumentsPanel ownerType="vehicle" ownerId={v.id} canEdit={canManage} />

      {statusOpen && <VehicleStatusDialog vehicleId={v.id} current={v.status} onClose={() => { setStatusOpen(false); qc.invalidateQueries({ queryKey: ['vehicles', vehicleId] }) }} />}
      {deleteOpen && (
        <Modal title="Delete vehicle" onClose={() => setDeleteOpen(false)}>
          <p className="text-sm text-gray-700">Delete {v.plate_number}? This cannot be undone.</p>
          <div className="mt-4 flex justify-end gap-2">
            <button type="button" onClick={() => setDeleteOpen(false)} className={secondaryButton}>Cancel</button>
            <button type="button" disabled={remove.isPending} onClick={() => remove.mutate()} className={primaryButton}>Confirm delete</button>
          </div>
        </Modal>
      )}
    </div>
  )
}
