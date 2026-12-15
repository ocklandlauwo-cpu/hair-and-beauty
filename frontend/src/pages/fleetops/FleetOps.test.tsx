import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { fleetOpsApi, type ExpenseRow, type IncidentRow, type ReminderRow } from '@/api/fleetOps'
import { fleetApi } from '@/api/fleet'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import ExpensesPage from './ExpensesPage'
import IncidentsPage from './IncidentsPage'
import RemindersPage, { daysText } from './RemindersPage'

vi.mock('@/api/fleetOps', async (orig) => ({
  ...(await orig<typeof import('@/api/fleetOps')>()),
  fleetOpsApi: {
    listExpenses: vi.fn(), createExpense: vi.fn(), voidExpense: vi.fn(),
    listIncidents: vi.fn(), createIncident: vi.fn(), updateIncident: vi.fn(), resolveIncident: vi.fn(),
    listReminders: vi.fn(), dueReminders: vi.fn(), createReminder: vi.fn(), updateReminder: vi.fn(), doneReminder: vi.fn(), deleteReminder: vi.fn(),
  },
}))
vi.mock('@/api/fleet', async (orig) => ({
  ...(await orig<typeof import('@/api/fleet')>()),
  fleetApi: { listVehicles: vi.fn() },
}))
vi.mock('@/api/paymentMethods', async (orig) => ({ ...(await orig<typeof import('@/api/paymentMethods')>()), paymentMethodsApi: { list: vi.fn() } }))

const meta = { current_page: 1, last_page: 1, per_page: 50, total: 1 }

const expense: ExpenseRow = {
  id: 1, vehicle: { id: 5, plate_number: 'MC123' }, category: 'repair', amount: 50000, spent_on: '2026-12-14', borne_by: 'business',
  driver: null, payment_method: 'cash', reference: null, description: 'Clutch plate', recorded_by: null, voided_at: null, void_reason: null,
}
const incident: IncidentRow = {
  id: 2, vehicle: { id: 5, plate_number: 'MC123', status: 'accident' }, driver: { id: 9, full_name: 'Asha' }, type: 'accident',
  occurred_on: '2026-12-14', location: 'Mwenge', description: 'Hit a wall', police_reference: null, authorization_reference: null,
  estimated_loss: 300000, insurance_claim_reference: null, insurance_status: 'none', insurance_amount: null, status: 'open',
  resolution: null, resolved_on: null, resolved_by: null, reported_by: null, created_at: null,
}
const reminder: ReminderRow = {
  id: 3, vehicle: { id: 5, plate_number: 'MC123' }, kind: 'insurance', title: 'Insurance', custom_title: null, due_on: '2026-12-20',
  days_left: 5, remind_days_before: 14, notes: null, done_at: null, done_by: null, done_note: null,
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  signInVehicle()
  vi.mocked(fleetApi.listVehicles).mockResolvedValue({ data: { data: [{ id: 5, plate_number: 'MC123', type: null, make: null, model: null, status: 'assigned', current_driver: null }], meta } } as never)
  vi.mocked(paymentMethodsApi.list).mockResolvedValue({ data: { data: [{ id: 1, code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 1 }] } } as never)
  vi.mocked(fleetOpsApi.listExpenses).mockResolvedValue({ data: { data: [expense], meta, totals: { amount: 50000, by_category: [{ category: 'repair', amount: 50000, count: 1 }] } } } as never)
  vi.mocked(fleetOpsApi.listIncidents).mockResolvedValue({ data: { data: [incident], meta } } as never)
  vi.mocked(fleetOpsApi.listReminders).mockResolvedValue({ data: { data: [reminder] } } as never)
  vi.mocked(fleetOpsApi.dueReminders).mockResolvedValue({ data: { data: [
    { source: 'licence', id: 9, title: 'Driving licence', kind: 'licence', vehicle: null, driver: { id: 9, full_name: 'Asha' }, due_on: '2026-12-13', days_left: -2 },
    { source: 'reminder', id: 3, title: 'Insurance', kind: 'insurance', vehicle: { id: 5, plate_number: 'MC123' }, driver: null, due_on: '2026-12-20', days_left: 5 },
  ] } } as never)
})

describe('ExpensesPage', () => {
  it('shows totals and adds an expense with the right body', async () => {
    vi.mocked(fleetOpsApi.createExpense).mockResolvedValue({ data: { data: expense } } as never)
    renderFleet(<ExpensesPage />, '/vehicle-expenses', '/vehicle-expenses')
    expect(await screen.findByText('Clutch plate')).toBeInTheDocument()
    expect(screen.getByText('Total spent').nextSibling).toHaveTextContent('50,000')

    await userEvent.click(screen.getByRole('button', { name: /Add expense/ }))
    const dialog = screen.getByRole('dialog')
    await within(dialog).findByRole('option', { name: 'MC123' })
    await userEvent.selectOptions(within(dialog).getByLabelText('Vehicle'), '5')
    await userEvent.selectOptions(within(dialog).getByLabelText('Category'), 'fuel')
    await userEvent.type(within(dialog).getByLabelText('Amount (TZS)'), '20000')
    await userEvent.selectOptions(within(dialog).getByLabelText('Paid for by'), 'driver')
    await userEvent.type(within(dialog).getByLabelText('Description'), 'Fuel')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add expense' }))
    await waitFor(() => expect(fleetOpsApi.createExpense).toHaveBeenCalledWith(expect.objectContaining({
      vehicle_id: 5, category: 'fuel', amount: 20000, borne_by: 'driver', description: 'Fuel', payment_method: null,
    })))
  })

  it('hides Add and Void without fleet.expenses', async () => {
    signInVehicle(['fleet.view'])
    renderFleet(<ExpensesPage />, '/vehicle-expenses', '/vehicle-expenses')
    await screen.findByText('Clutch plate')
    expect(screen.queryByRole('button', { name: /Add expense/ })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Void' })).toBeNull()
  })
})

describe('IncidentsPage', () => {
  it('records an incident, offering to set the vehicle status', async () => {
    vi.mocked(fleetOpsApi.createIncident).mockResolvedValue({ data: { data: incident } } as never)
    renderFleet(<IncidentsPage />, '/incidents', '/incidents')
    expect(await screen.findByText('Hit a wall')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: /Record incident/ }))
    const dialog = screen.getByRole('dialog')
    await within(dialog).findByRole('option', { name: 'MC123' })
    await userEvent.selectOptions(within(dialog).getByLabelText('Vehicle'), '5')
    await userEvent.selectOptions(within(dialog).getByLabelText('What happened'), 'theft')
    expect(within(dialog).getByLabelText('Also set the vehicle to Stolen')).toBeChecked()
    expect(within(dialog).getByText(/Stolen ends the driver's assignment/)).toBeInTheDocument()
    await userEvent.type(within(dialog).getByLabelText('Description'), 'Taken at night')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Record incident' }))
    await waitFor(() => expect(fleetOpsApi.createIncident).toHaveBeenCalledWith(expect.objectContaining({
      vehicle_id: 5, type: 'theft', description: 'Taken at night', set_vehicle_status: true, authorization_reference: null,
    })))
  })

  it('offers no status change to a user without fleet.manage', async () => {
    signInVehicle(['fleet.view', 'fleet.incidents'])
    vi.mocked(fleetOpsApi.createIncident).mockResolvedValue({ data: { data: incident } } as never)
    renderFleet(<IncidentsPage />, '/incidents', '/incidents')
    await userEvent.click(await screen.findByRole('button', { name: /Record incident/ }))
    const dialog = screen.getByRole('dialog')
    await within(dialog).findByRole('option', { name: 'MC123' })
    await userEvent.selectOptions(within(dialog).getByLabelText('Vehicle'), '5')
    await userEvent.selectOptions(within(dialog).getByLabelText('What happened'), 'theft')
    expect(within(dialog).queryByLabelText('Also set the vehicle to Stolen')).toBeNull()
    expect(within(dialog).queryByRole('option', { name: 'Repossession' })).toBeNull()
    await userEvent.type(within(dialog).getByLabelText('Description'), 'Taken')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Record incident' }))
    await waitFor(() => expect(fleetOpsApi.createIncident).toHaveBeenCalledWith(expect.objectContaining({ set_vehicle_status: false })))
  })

  it('asks for the authorisation reference on a repossession', async () => {
    renderFleet(<IncidentsPage />, '/incidents', '/incidents')
    await userEvent.click(await screen.findByRole('button', { name: /Record incident/ }))
    const dialog = screen.getByRole('dialog')
    await within(dialog).findByRole('option', { name: 'MC123' })
    await userEvent.selectOptions(within(dialog).getByLabelText('Vehicle'), '5')
    await userEvent.selectOptions(within(dialog).getByLabelText('What happened'), 'repossession')
    await userEvent.type(within(dialog).getByLabelText('Description'), 'Recovered')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Record incident' }))
    expect(await within(dialog).findByText('A repossession needs the legal authorisation reference.')).toBeInTheDocument()
    expect(fleetOpsApi.createIncident).not.toHaveBeenCalled()
  })

  it('resolves an open incident', async () => {
    vi.mocked(fleetOpsApi.resolveIncident).mockResolvedValue({ data: { data: incident } } as never)
    renderFleet(<IncidentsPage />, '/incidents', '/incidents')
    await userEvent.click(await screen.findByRole('button', { name: 'Resolve' }))
    await userEvent.type(screen.getByLabelText('How it was resolved'), 'Repaired')
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Resolve' }))
    await waitFor(() => expect(fleetOpsApi.resolveIncident).toHaveBeenCalledWith(2, expect.objectContaining({ resolution: 'Repaired' })))
  })
})

describe('RemindersPage', () => {
  it('words days left', () => {
    expect(daysText(-1)).toBe('1 day overdue')
    expect(daysText(-3)).toBe('3 days overdue')
    expect(daysText(0)).toBe('Due today')
    expect(daysText(1)).toBe('In 1 day')
  })

  it('shows Due soon with overdue licences and marks a reminder done with the next date', async () => {
    vi.mocked(fleetOpsApi.doneReminder).mockResolvedValue({ data: { data: reminder, next: null } } as never)
    renderFleet(<RemindersPage />, '/reminders', '/reminders')
    const due = await screen.findByRole('region', { name: 'Due soon' })
    expect(await within(due).findByText('Driving licence')).toBeInTheDocument()
    expect(within(due).getByText('2 days overdue')).toBeInTheDocument()
    expect(within(due).getByRole('link', { name: 'Asha' })).toHaveAttribute('href', '/drivers/9')

    await userEvent.click(await screen.findByRole('button', { name: 'Done' }))
    await userEvent.type(screen.getByLabelText('Next due on (optional, e.g. after renewing)'), '2027-12-20')
    await userEvent.click(screen.getByRole('button', { name: 'Mark done' }))
    await waitFor(() => expect(fleetOpsApi.doneReminder).toHaveBeenCalledWith(3, { note: null, next_due_on: '2027-12-20' }))
  })

  it('adds a reminder', async () => {
    vi.mocked(fleetOpsApi.createReminder).mockResolvedValue({ data: { data: reminder } } as never)
    renderFleet(<RemindersPage />, '/reminders', '/reminders')
    await userEvent.click(await screen.findByRole('button', { name: /Add reminder/ }))
    const dialog = screen.getByRole('dialog')
    await within(dialog).findByRole('option', { name: 'MC123' })
    await userEvent.selectOptions(within(dialog).getByLabelText('Vehicle'), '5')
    await userEvent.selectOptions(within(dialog).getByLabelText('What expires'), 'road_licence')
    await userEvent.type(within(dialog).getByLabelText('Expires or due on'), '2027-01-31')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Add reminder' }))
    await waitFor(() => expect(fleetOpsApi.createReminder).toHaveBeenCalledWith({
      vehicle_id: 5, kind: 'road_licence', title: null, due_on: '2027-01-31', remind_days_before: 14, notes: null,
    }))
  })

  it('hides the write buttons without fleet.manage', async () => {
    signInVehicle(['fleet.view'])
    renderFleet(<RemindersPage />, '/reminders', '/reminders')
    await screen.findByText('Driving licence')
    expect(screen.queryByRole('button', { name: /Add reminder/ })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Done' })).toBeNull()
  })
})
