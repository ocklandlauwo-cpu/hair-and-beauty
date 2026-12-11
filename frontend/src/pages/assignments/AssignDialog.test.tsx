import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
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
  signInVehicle()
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
})
