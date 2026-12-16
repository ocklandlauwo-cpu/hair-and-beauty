import { useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Plus } from 'lucide-react'
import DataTable from '@/components/ui/DataTable'
import Badge from '@/components/ui/Badge'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'
import { darToday, fieldErrorsOf, fmtMoney } from '@/api/rent'
import {
  INCIDENT_TYPES, INSURANCE_STATUSES, fleetOpsApi,
  type IncidentRow, type IncidentType, type InsuranceStatus,
} from '@/api/fleetOps'
import { VehicleOptions, useAllVehicles, vehicleParam } from './shared'

const typeLabel = (t: string) => INCIDENT_TYPES.find(x => x.value === t)?.label ?? t
const insuranceLabel = (s: string) => INSURANCE_STATUSES.find(x => x.value === s)?.label ?? s
const numOrNull = (s: string) => (s.trim() === '' ? null : Number(s))

function useIncidentSaved(onClose: () => void, message: string) {
  const qc = useQueryClient()
  return () => {
    qc.invalidateQueries({ queryKey: ['vehicle-incidents'] })
    qc.invalidateQueries({ queryKey: ['vehicles'] })
    qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
    qc.invalidateQueries({ queryKey: ['rent'] })
    toast.success(message)
    onClose()
  }
}

function AddIncidentDialog({ defaultVehicle, onClose }: { defaultVehicle: string; onClose: () => void }) {
  const { can } = usePermissions()
  const today = darToday()
  const { data: vehicles } = useAllVehicles()
  const [vehicleId, setVehicleId] = useState(defaultVehicle)
  const [type, setType] = useState<IncidentType | ''>('')
  const [occurredOn, setOccurredOn] = useState(today)
  const [location, setLocation] = useState('')
  const [description, setDescription] = useState('')
  const [police, setPolice] = useState('')
  const [authorization, setAuthorization] = useState('')
  const [loss, setLoss] = useState('')
  const [setStatus, setSetStatus] = useState(true)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)
  const saved = useIncidentSaved(onClose, 'Incident recorded.')

  const types = INCIDENT_TYPES.filter(t => t.value !== 'repossession' || can('fleet.manage'))
  // Changing the vehicle status needs fleet.manage (as on the vehicle page).
  const setsStatus = can('fleet.manage') ? INCIDENT_TYPES.find(t => t.value === type)?.setsStatus : undefined

  const save = useMutation({
    mutationFn: () => fleetOpsApi.createIncident({
      vehicle_id: Number(vehicleId), type: type as IncidentType, occurred_on: occurredOn, description: description.trim(),
      location: location.trim() || null, police_reference: police.trim() || null, estimated_loss: numOrNull(loss),
      authorization_reference: type === 'repossession' ? authorization.trim() || null : null,
      set_vehicle_status: setsStatus ? setStatus : false,
    }),
    onSuccess: saved,
    onError: err => {
      const fe = fieldErrorsOf(err)
      if (fe && !fe.status) { setErrors(fe); setError(null) } else setError(fe ? Object.values(fe)[0] : apiErrorMessage(err, 'Could not record the incident.'))
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)
    const errs: Record<string, string> = {}
    if (!vehicleId) errs.vehicle_id = 'Choose the vehicle.'
    if (!type) errs.type = 'Choose what happened.'
    if (!occurredOn || occurredOn > today) errs.occurred_on = 'The date cannot be in the future.'
    if (!description.trim()) errs.description = 'Describe what happened.'
    if (type === 'repossession' && !authorization.trim()) errs.authorization_reference = 'A repossession needs the legal authorisation reference.'
    if (loss.trim() !== '' && !(Number(loss) >= 0)) errs.estimated_loss = 'Enter 0 or more.'
    setErrors(errs)
    if (Object.keys(errs).length === 0) save.mutate()
  }

  return (
    <Modal title="Record incident" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field id="in-vehicle" label="Vehicle" error={errors.vehicle_id}>
            <select id="in-vehicle" value={vehicleId} onChange={e => setVehicleId(e.target.value)} className={inputClass}>
              <option value="">Select…</option>
              <VehicleOptions vehicles={vehicles} />
            </select>
          </Field>
          <Field id="in-type" label="What happened" error={errors.type}>
            <select id="in-type" value={type} onChange={e => setType(e.target.value as IncidentType)} className={inputClass}>
              <option value="">Select…</option>
              {types.map(t => <option key={t.value} value={t.value}>{t.label}</option>)}
            </select>
          </Field>
          <Field id="in-date" label="Date" error={errors.occurred_on}>
            <input id="in-date" type="date" value={occurredOn} max={today} onChange={e => setOccurredOn(e.target.value)} className={inputClass} />
          </Field>
          <Field id="in-location" label="Location (optional)" error={errors.location}>
            <input id="in-location" value={location} maxLength={200} onChange={e => setLocation(e.target.value)} className={inputClass} />
          </Field>
          <Field id="in-police" label="Police reference (optional)" error={errors.police_reference}>
            <input id="in-police" value={police} maxLength={100} onChange={e => setPolice(e.target.value)} className={inputClass} />
          </Field>
          <Field id="in-loss" label="Estimated loss (TZS, optional)" error={errors.estimated_loss}>
            <input id="in-loss" type="number" min="0" step="1" value={loss} onChange={e => setLoss(e.target.value)} className={inputClass} />
          </Field>
        </div>
        {type === 'repossession' && (
          <Field id="in-auth" label="Legal authorisation reference" error={errors.authorization_reference}>
            <input id="in-auth" value={authorization} maxLength={200} onChange={e => setAuthorization(e.target.value)} className={inputClass} />
          </Field>
        )}
        <Field id="in-description" label="Description" error={errors.description}>
          <textarea id="in-description" rows={3} maxLength={2000} value={description} onChange={e => setDescription(e.target.value)} className={inputClass} />
        </Field>
        {setsStatus && (
          <label className="flex items-center gap-2 text-sm text-gray-700">
            <input type="checkbox" checked={setStatus} onChange={e => setSetStatus(e.target.checked)} className="h-4 w-4 rounded border-gray-300" />
            Also set the vehicle to {setsStatus}
          </label>
        )}
        {type === 'theft' && setStatus && (
          <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">Stolen ends the driver's assignment and rent agreement today.</p>
        )}
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>Record incident</button>
        </div>
      </form>
    </Modal>
  )
}

function EditIncidentDialog({ incident, onClose }: { incident: IncidentRow; onClose: () => void }) {
  const [location, setLocation] = useState(incident.location ?? '')
  const [police, setPolice] = useState(incident.police_reference ?? '')
  const [loss, setLoss] = useState(incident.estimated_loss === null ? '' : String(incident.estimated_loss))
  const [claim, setClaim] = useState(incident.insurance_claim_reference ?? '')
  const [insurance, setInsurance] = useState<InsuranceStatus>(incident.insurance_status)
  const [insuranceAmount, setInsuranceAmount] = useState(incident.insurance_amount === null ? '' : String(incident.insurance_amount))
  const [error, setError] = useState<string | null>(null)
  const saved = useIncidentSaved(onClose, 'Incident updated.')

  const save = useMutation({
    mutationFn: () => fleetOpsApi.updateIncident(incident.id, {
      location: location.trim() || null, police_reference: police.trim() || null, estimated_loss: numOrNull(loss),
      insurance_claim_reference: claim.trim() || null, insurance_status: insurance, insurance_amount: numOrNull(insuranceAmount),
    }),
    onSuccess: saved,
    onError: err => {
      const fe = fieldErrorsOf(err)
      setError(fe ? Object.values(fe)[0] : apiErrorMessage(err, 'Could not update the incident.'))
    },
  })

  return (
    <Modal title="Incident details and insurance" onClose={onClose}>
      <form onSubmit={e => { e.preventDefault(); setError(null); save.mutate() }} className="space-y-4">
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field id="ie-location" label="Location"><input id="ie-location" value={location} maxLength={200} onChange={e => setLocation(e.target.value)} className={inputClass} /></Field>
          <Field id="ie-police" label="Police reference"><input id="ie-police" value={police} maxLength={100} onChange={e => setPolice(e.target.value)} className={inputClass} /></Field>
          <Field id="ie-loss" label="Estimated loss (TZS)"><input id="ie-loss" type="number" min="0" value={loss} onChange={e => setLoss(e.target.value)} className={inputClass} /></Field>
          <Field id="ie-claim" label="Insurance claim reference"><input id="ie-claim" value={claim} maxLength={100} onChange={e => setClaim(e.target.value)} className={inputClass} /></Field>
          <Field id="ie-insurance" label="Insurance">
            <select id="ie-insurance" value={insurance} onChange={e => setInsurance(e.target.value as InsuranceStatus)} className={inputClass}>
              {INSURANCE_STATUSES.map(s => <option key={s.value} value={s.value}>{s.label}</option>)}
            </select>
          </Field>
          <Field id="ie-insurance-amount" label="Amount received (TZS)"><input id="ie-insurance-amount" type="number" min="0" value={insuranceAmount} onChange={e => setInsuranceAmount(e.target.value)} className={inputClass} /></Field>
        </div>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>Save</button>
        </div>
      </form>
    </Modal>
  )
}

function ResolveIncidentDialog({ incident, onClose }: { incident: IncidentRow; onClose: () => void }) {
  const today = darToday()
  const [resolution, setResolution] = useState('')
  const [resolvedOn, setResolvedOn] = useState(today)
  const [errors, setErrors] = useState<Record<string, string>>({})
  const saved = useIncidentSaved(onClose, 'Incident resolved.')

  const save = useMutation({
    mutationFn: () => fleetOpsApi.resolveIncident(incident.id, { resolution: resolution.trim(), resolved_on: resolvedOn }),
    onSuccess: saved,
    onError: err => setErrors(fieldErrorsOf(err) ?? { resolution: apiErrorMessage(err, 'Could not resolve the incident.') }),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const errs: Record<string, string> = {}
    if (!resolution.trim()) errs.resolution = 'Say how it was resolved.'
    if (!resolvedOn || resolvedOn > today) errs.resolved_on = 'The date cannot be in the future.'
    else if (resolvedOn < incident.occurred_on) errs.resolved_on = `The date cannot be before the incident (${incident.occurred_on}).`
    setErrors(errs)
    if (Object.keys(errs).length === 0) save.mutate()
  }

  return (
    <Modal title="Resolve incident" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <Field id="ir-resolution" label="How it was resolved" error={errors.resolution ?? errors.incident}>
          <textarea id="ir-resolution" rows={3} maxLength={2000} value={resolution} onChange={e => setResolution(e.target.value)} className={inputClass} />
        </Field>
        <Field id="ir-date" label="Resolved on" error={errors.resolved_on}>
          <input id="ir-date" type="date" value={resolvedOn} min={incident.occurred_on} max={today} onChange={e => setResolvedOn(e.target.value)} className={inputClass} />
        </Field>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>Resolve</button>
        </div>
      </form>
    </Modal>
  )
}

/** Vehicle V5: accidents, thefts, breakdowns and repossessions, with insurance and resolution. */
export default function IncidentsPage() {
  const [search] = useSearchParams()
  const { can } = usePermissions()
  const canManage = can('fleet.incidents')
  const vehicleId = vehicleParam(search)
  const [status, setStatus] = useState<'' | 'open' | 'resolved'>('')
  const [type, setType] = useState<'' | IncidentType>('')
  const [adding, setAdding] = useState(false)
  const [editing, setEditing] = useState<IncidentRow | null>(null)
  const [resolving, setResolving] = useState<IncidentRow | null>(null)

  const params = { ...(vehicleId ? { vehicle_id: Number(vehicleId) } : {}), ...(status ? { status } : {}), ...(type ? { type } : {}) }
  const { data, isLoading } = useQuery({
    queryKey: ['vehicle-incidents', params],
    queryFn: () => fleetOpsApi.listIncidents(params).then(r => r.data),
  })

  const columns = [
    { key: 'date', header: 'Date', render: (i: IncidentRow) => i.occurred_on },
    {
      key: 'vehicle', header: 'Vehicle',
      render: (i: IncidentRow) => (i.vehicle ? <Link to={`/fleet/${i.vehicle.id}`} className="text-primary-700 hover:underline">{i.vehicle.plate_number}</Link> : '—'),
    },
    { key: 'type', header: 'Type', render: (i: IncidentRow) => typeLabel(i.type) },
    { key: 'driver', header: 'Driver', render: (i: IncidentRow) => i.driver?.full_name ?? '—' },
    {
      key: 'description', header: 'What happened',
      render: (i: IncidentRow) => (
        <>
          {i.description}
          {i.reported_by_driver && <span className="ml-2 rounded-full bg-blue-50 px-2 py-0.5 text-xs text-blue-700">From the driver</span>}
        </>
      ),
    },
    { key: 'loss', header: 'Estimated loss', className: 'text-right', render: (i: IncidentRow) => fmtMoney(i.estimated_loss) },
    {
      key: 'insurance', header: 'Insurance',
      render: (i: IncidentRow) => (i.insurance_status === 'none' ? '—' : `${insuranceLabel(i.insurance_status)}${i.insurance_amount !== null ? ` · ${fmtMoney(i.insurance_amount)}` : ''}`),
    },
    {
      key: 'status', header: 'Status',
      render: (i: IncidentRow) => (i.status === 'open'
        ? <Badge variant="warning">Open</Badge>
        : <span title={i.resolution ?? undefined}><Badge variant="success">Resolved</Badge></span>),
    },
    ...(canManage
      ? [{
          key: 'actions', header: '',
          render: (i: IncidentRow) => (i.status === 'resolved' ? null : (
            <div className="flex justify-end gap-2">
              <button type="button" onClick={() => setEditing(i)} className={secondaryButton}>Edit</button>
              <button type="button" onClick={() => setResolving(i)} className={secondaryButton}>Resolve</button>
            </div>
          )),
        }]
      : []),
  ]

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold text-gray-900">Incidents</h1>
        {canManage && (
          <button type="button" onClick={() => setAdding(true)} className="flex items-center gap-2 rounded-xl bg-primary-600 px-4 h-10 text-sm font-semibold text-white hover:bg-primary-700">
            <Plus size={16} /> Record incident
          </button>
        )}
      </div>
      <div className="flex flex-wrap gap-3">
        <select aria-label="Status" value={status} onChange={e => setStatus(e.target.value as '' | 'open' | 'resolved')} className={`${inputClass} w-40`}>
          <option value="">Open and resolved</option>
          <option value="open">Open</option>
          <option value="resolved">Resolved</option>
        </select>
        <select aria-label="Type" value={type} onChange={e => setType(e.target.value as '' | IncidentType)} className={`${inputClass} w-40`}>
          <option value="">All types</option>
          {INCIDENT_TYPES.map(t => <option key={t.value} value={t.value}>{t.label}</option>)}
        </select>
      </div>
      <DataTable columns={columns} data={data?.data ?? []} isLoading={isLoading} emptyMessage="No incidents recorded." />
      {adding && <AddIncidentDialog defaultVehicle={vehicleId} onClose={() => setAdding(false)} />}
      {editing && <EditIncidentDialog incident={editing} onClose={() => setEditing(null)} />}
      {resolving && <ResolveIncidentDialog incident={resolving} onClose={() => setResolving(null)} />}
    </div>
  )
}
