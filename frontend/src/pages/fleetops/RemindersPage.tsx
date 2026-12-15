import { useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Plus } from 'lucide-react'
import DataTable from '@/components/ui/DataTable'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'
import { darToday, fieldErrorsOf } from '@/api/rent'
import { REMINDER_KINDS, fleetOpsApi, type DueRow, type ReminderKind, type ReminderRow } from '@/api/fleetOps'
import { VehicleOptions, useAllVehicles, vehicleParam } from './shared'

export function daysText(days: number): string {
  if (days < 0) return `${-days} day${days === -1 ? '' : 's'} overdue`
  if (days === 0) return 'Due today'
  return `In ${days} day${days === 1 ? '' : 's'}`
}

function DaysCell({ days }: { days: number }) {
  return <span className={days < 0 ? 'font-semibold text-red-600' : days <= 7 ? 'text-amber-700' : 'text-gray-700'}>{daysText(days)}</span>
}

function useRemindersChanged(onClose: () => void, message: string) {
  const qc = useQueryClient()
  return () => {
    qc.invalidateQueries({ queryKey: ['fleet-reminders'] })
    qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
    toast.success(message)
    onClose()
  }
}

/** Add (no `reminder`) or edit an open reminder. */
function ReminderDialog({ reminder, defaultVehicle, onClose }: { reminder?: ReminderRow; defaultVehicle: string; onClose: () => void }) {
  const { data: vehicles } = useAllVehicles()
  const [vehicleId, setVehicleId] = useState(reminder ? String(reminder.vehicle?.id ?? '') : defaultVehicle)
  const [kind, setKind] = useState<ReminderKind | ''>(reminder?.kind ?? '')
  const [title, setTitle] = useState(reminder?.custom_title ?? '')
  const [dueOn, setDueOn] = useState(reminder?.due_on ?? '')
  const [daysBefore, setDaysBefore] = useState(String(reminder?.remind_days_before ?? 14))
  const [notes, setNotes] = useState(reminder?.notes ?? '')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const done = useRemindersChanged(onClose, reminder ? 'Reminder updated.' : 'Reminder added.')

  const save = useMutation({
    mutationFn: () => {
      const body = { kind: kind as ReminderKind, title: title.trim() || null, due_on: dueOn, remind_days_before: Number(daysBefore), notes: notes.trim() || null }
      return reminder ? fleetOpsApi.updateReminder(reminder.id, body) : fleetOpsApi.createReminder({ ...body, vehicle_id: Number(vehicleId) })
    },
    onSuccess: done,
    onError: err => setErrors(fieldErrorsOf(err) ?? { due_on: apiErrorMessage(err, 'Could not save the reminder.') }),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const errs: Record<string, string> = {}
    if (!reminder && !vehicleId) errs.vehicle_id = 'Choose the vehicle.'
    if (!kind) errs.kind = 'Choose what expires.'
    if (!dueOn) errs.due_on = 'Choose the date.'
    const n = Number(daysBefore)
    if (!Number.isInteger(n) || n < 0 || n > 180) errs.remind_days_before = 'Enter 0 to 180 days.'
    setErrors(errs)
    if (Object.keys(errs).length === 0) save.mutate()
  }

  return (
    <Modal title={reminder ? 'Edit reminder' : 'Add reminder'} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          {!reminder && (
            <Field id="rm-vehicle" label="Vehicle" error={errors.vehicle_id}>
              <select id="rm-vehicle" value={vehicleId} onChange={e => setVehicleId(e.target.value)} className={inputClass}>
                <option value="">Select…</option>
                <VehicleOptions vehicles={vehicles} />
              </select>
            </Field>
          )}
          <Field id="rm-kind" label="What expires" error={errors.kind}>
            <select id="rm-kind" value={kind} onChange={e => setKind(e.target.value as ReminderKind)} className={inputClass}>
              <option value="">Select…</option>
              {REMINDER_KINDS.map(k => <option key={k.value} value={k.value}>{k.label}</option>)}
            </select>
          </Field>
          <Field id="rm-title" label="Name (optional)" error={errors.title}>
            <input id="rm-title" value={title} maxLength={100} onChange={e => setTitle(e.target.value)} className={inputClass} />
          </Field>
          <Field id="rm-due" label="Expires or due on" error={errors.due_on}>
            <input id="rm-due" type="date" value={dueOn} onChange={e => setDueOn(e.target.value)} className={inputClass} />
          </Field>
          <Field id="rm-days" label="Remind me (days before)" error={errors.remind_days_before}>
            <input id="rm-days" type="number" min="0" max="180" value={daysBefore} onChange={e => setDaysBefore(e.target.value)} className={inputClass} />
          </Field>
        </div>
        <Field id="rm-notes" label="Notes (optional)" error={errors.notes}>
          <textarea id="rm-notes" rows={2} maxLength={1000} value={notes} onChange={e => setNotes(e.target.value)} className={inputClass} />
        </Field>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>{reminder ? 'Save' : 'Add reminder'}</button>
        </div>
      </form>
    </Modal>
  )
}

function DoneDialog({ reminder, onClose }: { reminder: ReminderRow; onClose: () => void }) {
  const [note, setNote] = useState('')
  const [next, setNext] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const done = useRemindersChanged(onClose, 'Reminder done.')

  const save = useMutation({
    mutationFn: () => fleetOpsApi.doneReminder(reminder.id, { note: note.trim() || null, next_due_on: next || null }),
    onSuccess: done,
    onError: err => setErrors(fieldErrorsOf(err) ?? { next_due_on: apiErrorMessage(err, 'Could not mark it done.') }),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    if (next && next <= reminder.due_on) { setErrors({ next_due_on: `The next due date must be after ${reminder.due_on}.` }); return }
    setErrors({})
    save.mutate()
  }

  return (
    <Modal title={`Done: ${reminder.title}`} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-gray-600">{reminder.vehicle?.plate_number} · due {reminder.due_on}</p>
        <Field id="rd-note" label="Note (optional)" error={errors.note}>
          <input id="rd-note" value={note} maxLength={500} onChange={e => setNote(e.target.value)} className={inputClass} />
        </Field>
        <Field id="rd-next" label="Next due on (optional, e.g. after renewing)" error={errors.next_due_on}>
          <input id="rd-next" type="date" value={next} min={reminder.due_on} onChange={e => setNext(e.target.value)} className={inputClass} />
        </Field>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>Mark done</button>
        </div>
      </form>
    </Modal>
  )
}

/** Vehicle V5: expiry reminders (insurance, road licence…) and drivers' licences expiring soon. */
export default function RemindersPage() {
  const qc = useQueryClient()
  const [search] = useSearchParams()
  const { can } = usePermissions()
  const canManage = can('fleet.manage')
  const vehicleId = vehicleParam(search)
  const [adding, setAdding] = useState(false)
  const [editing, setEditing] = useState<ReminderRow | null>(null)
  const [finishing, setFinishing] = useState<ReminderRow | null>(null)
  const today = darToday()

  const due = useQuery({ queryKey: ['fleet-reminders', 'due'], queryFn: () => fleetOpsApi.dueReminders().then(r => r.data.data) })
  const open = useQuery({
    queryKey: ['fleet-reminders', 'open', vehicleId],
    queryFn: () => fleetOpsApi.listReminders(vehicleId ? { vehicle_id: Number(vehicleId) } : {}).then(r => r.data.data),
  })

  const remove = useMutation({
    mutationFn: (id: number) => fleetOpsApi.deleteReminder(id),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['fleet-reminders'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      toast.success('Reminder deleted.')
    },
    onError: err => toast.error(apiErrorMessage(err, 'Could not delete the reminder.')),
  })

  const dueRows = (due.data ?? []).map((r, i) => ({ ...r, key: `${r.source}-${r.id}`, id: i }))
  const dueColumns = [
    { key: 'title', header: 'What', render: (r: DueRow) => r.title },
    {
      key: 'who', header: 'Vehicle or driver',
      render: (r: DueRow) => r.vehicle
        ? <Link to={`/fleet/${r.vehicle.id}`} className="text-primary-700 hover:underline">{r.vehicle.plate_number}</Link>
        : r.driver ? <Link to={`/drivers/${r.driver.id}`} className="text-primary-700 hover:underline">{r.driver.full_name}</Link> : '—',
    },
    { key: 'due', header: 'Due on', render: (r: DueRow) => r.due_on },
    { key: 'left', header: '', render: (r: DueRow) => <DaysCell days={r.days_left} /> },
  ]

  const columns = [
    { key: 'vehicle', header: 'Vehicle', render: (r: ReminderRow) => r.vehicle?.plate_number ?? '—' },
    { key: 'title', header: 'What', render: (r: ReminderRow) => r.title },
    { key: 'due', header: 'Due on', render: (r: ReminderRow) => r.due_on },
    { key: 'left', header: '', render: (r: ReminderRow) => <DaysCell days={r.days_left} /> },
    { key: 'window', header: 'Remind', render: (r: ReminderRow) => `${r.remind_days_before} days before` },
    { key: 'notes', header: 'Notes', render: (r: ReminderRow) => r.notes ?? '—' },
    ...(canManage
      ? [{
          key: 'actions', header: '',
          render: (r: ReminderRow) => (
            <div className="flex justify-end gap-2">
              <button type="button" onClick={() => setFinishing(r)} className={primaryButton}>Done</button>
              <button type="button" onClick={() => setEditing(r)} className={secondaryButton}>Edit</button>
              <button type="button" disabled={remove.isPending} onClick={() => { if (window.confirm(`Delete the reminder "${r.title}"?`)) remove.mutate(r.id) }} className={secondaryButton}>Delete</button>
            </div>
          ),
        }]
      : []),
  ]

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold text-gray-900">Reminders</h1>
        {canManage && (
          <button type="button" onClick={() => setAdding(true)} className="flex items-center gap-2 rounded-xl bg-primary-600 px-4 h-10 text-sm font-semibold text-white hover:bg-primary-700">
            <Plus size={16} /> Add reminder
          </button>
        )}
      </div>

      <section aria-label="Due soon" className="space-y-2">
        <h2 className="text-base font-semibold text-gray-900">Due soon ({dueRows.length})</h2>
        <p className="text-sm text-gray-600">Overdue items, items inside their reminder window, and drivers' licences expiring within 30 days. Today is {today}.</p>
        <DataTable columns={dueColumns} data={dueRows} isLoading={due.isLoading} emptyMessage="Nothing is due." rowClassName={r => (r.days_left < 0 ? 'bg-red-50/60' : undefined)} />
      </section>

      <section className="space-y-2">
        <h2 className="text-base font-semibold text-gray-900">All open reminders</h2>
        <DataTable columns={columns} data={open.data ?? []} isLoading={open.isLoading} emptyMessage="No reminders yet. Add insurance or road licence expiry dates." />
      </section>

      {adding && <ReminderDialog defaultVehicle={vehicleId} onClose={() => setAdding(false)} />}
      {editing && <ReminderDialog reminder={editing} defaultVehicle="" onClose={() => setEditing(null)} />}
      {finishing && <DoneDialog reminder={finishing} onClose={() => setFinishing(null)} />}
    </div>
  )
}
