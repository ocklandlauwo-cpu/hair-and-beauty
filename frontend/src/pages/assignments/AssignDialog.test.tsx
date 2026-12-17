import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { fleetApi } from '@/api/fleet'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet, axiosError } from '@/test/fleetTestUtils'
import AssignDialog from './AssignDialog'

vi.mock('@/api/fleet', () => ({ fleetApi: { listVehicles: vi.fn(), listDrivers: vi.fn(), assign: vi.fn() } }))

const page = <T,>(data: T[]) => ({ data: { data, meta: { current_page: 1, last_page: 1, per_page: 50, total: data.length } } }) as never

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  // V1 tests: a role without rent.manage, so the dialog has no Rent section.
  signInVehicle(['fleet.view', 'assignments.manage'])
  vi.mocked(fleetApi.listVehicles).mockResolvedValue(page([
    { id: 1, plate_number: 'MC111AAA', type: null, make: null, model: null, status: 'available', current_driver: null },
  ]))
  vi.mocked(fleetApi.listDrivers).mockResolvedValue(page([
    { id: 10, full_name: 'Free Driver', phone: null, status: 'active', current_vehicle: null },
    { id: 11, full_name: 'Busy Driver', phone: null, status: 'active', current_vehicle: { id: 5, plate_number: 'MC555' } },
  ]))
})

describe('AssignDialog', () => {
  it('offers only available vehicles and active drivers without a vehicle', async () => {
    renderFleet(<AssignDialog onClose={() => {}} />)
    expect(await screen.findByRole('option', { name: 'MC111AAA' })).toBeInTheDocument()
    expect(await screen.findByRole('option', { name: 'Free Driver' })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: 'Busy Driver' })).toBeNull()
    expect(fleetApi.listVehicles).toHaveBeenCalledWith(expect.objectContaining({ status: 'available' }))
    expect(fleetApi.listDrivers).toHaveBeenCalledWith(expect.objectContaining({ status: 'active' }))
  })

  it('shows the server error for an unavailable vehicle', async () => {
    vi.mocked(fleetApi.assign).mockRejectedValue(axiosError(422, { message: 'x', errors: { vehicle_id: ['This vehicle is not available.'] } }))
    renderFleet(<AssignDialog onClose={() => {}} />)
    await screen.findByRole('option', { name: 'MC111AAA' })
    await screen.findByRole('option', { name: 'Free Driver' })
    await userEvent.selectOptions(screen.getByLabelText('Vehicle'), '1')
    await userEvent.selectOptions(screen.getByLabelText('Driver'), '10')
    await userEvent.click(screen.getByRole('button', { name: /^assign$/i }))
    expect(await screen.findByText('This vehicle is not available.')).toBeInTheDocument()
  })

  it('does not allow a start date in the future', async () => {
    renderFleet(<AssignDialog onClose={() => {}} />)
    const date = await screen.findByLabelText(/start date/i)
    expect(date).toHaveAttribute('max', (date as HTMLInputElement).value)
  })

  it('posts rent with weekly fields for a user with rent.manage', async () => {
    signInVehicle()
    vi.mocked(fleetApi.assign).mockResolvedValue({ data: { data: {} } } as never)
    renderFleet(<AssignDialog onClose={() => {}} />)
    await screen.findByRole('option', { name: 'MC111AAA' })
    await screen.findByRole('option', { name: 'Free Driver' })
    await userEvent.selectOptions(screen.getByLabelText('Vehicle'), '1')
    await userEvent.selectOptions(screen.getByLabelText('Driver'), '10')
    const start = (screen.getByLabelText('Start date') as HTMLInputElement).value
    await userEvent.click(screen.getByRole('button', { name: /^assign$/i }))
    expect(await screen.findByText('Enter a rent amount above 0.')).toBeInTheDocument()
    expect(fleetApi.assign).not.toHaveBeenCalled()

    await userEvent.type(screen.getByLabelText('Rent amount (TZS)'), '70000')
    await userEvent.selectOptions(screen.getByLabelText('Due day'), '1')
    await userEvent.click(screen.getByRole('button', { name: /^assign$/i }))
    await waitFor(() => expect(fleetApi.assign).toHaveBeenCalledWith({
      vehicle_id: 1, driver_id: 10, starts_on: start, start_mileage: null, start_condition: null,
      rent: { frequency: 'weekly', amount: 70000, due_weekday: 1, grace_days: 0, starts_on: start, deposit_amount: 0 },
    }))
  })

  it('shows no Rent section and sends no rent without rent.manage', async () => {
    vi.mocked(fleetApi.assign).mockResolvedValue({ data: { data: {} } } as never)
    renderFleet(<AssignDialog onClose={() => {}} />)
    await screen.findByRole('option', { name: 'MC111AAA' })
    await screen.findByRole('option', { name: 'Free Driver' })
    expect(screen.queryByLabelText('Rent amount (TZS)')).toBeNull()
    await userEvent.selectOptions(screen.getByLabelText('Vehicle'), '1')
    await userEvent.selectOptions(screen.getByLabelText('Driver'), '10')
    await userEvent.click(screen.getByRole('button', { name: /^assign$/i }))
    await waitFor(() => expect(fleetApi.assign).toHaveBeenCalled())
    expect(vi.mocked(fleetApi.assign).mock.calls[0][0]).not.toHaveProperty('rent')
  })

  it('sends the handover mileage and condition', async () => {
    signInVehicle(['fleet.view', 'assignments.manage'])
    vi.mocked(fleetApi.assign).mockResolvedValue({ data: { data: {} } } as never)
    renderFleet(<AssignDialog onClose={() => {}} />)
    await screen.findByRole('option', { name: 'MC111AAA' })
    await screen.findByRole('option', { name: 'Free Driver' })
    await userEvent.selectOptions(screen.getByLabelText('Vehicle'), '1')
    await userEvent.selectOptions(screen.getByLabelText('Driver'), '10')
    await userEvent.type(screen.getByLabelText('Mileage at handover (km)'), '12500')
    await userEvent.type(screen.getByLabelText('Condition at handover'), '  Good, small scratch.  ')
    await userEvent.click(screen.getByRole('button', { name: /^assign$/i }))
    await waitFor(() => expect(fleetApi.assign).toHaveBeenCalledWith(expect.objectContaining({ start_mileage: 12500, start_condition: 'Good, small scratch.' })))
  })
})
