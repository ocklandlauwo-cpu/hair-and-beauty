import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { fleetApi } from '@/api/fleet'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet, axiosError } from '@/test/fleetTestUtils'
import VehicleFormPage from './VehicleFormPage'

vi.mock('@/api/fleet', () => ({
  fleetApi: { listVehicleTypes: vi.fn(), createVehicle: vi.fn(), updateVehicle: vi.fn(), getVehicle: vi.fn() },
}))

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  signInVehicle()
  vi.mocked(fleetApi.listVehicleTypes).mockResolvedValue({ data: { data: [{ id: 2, name: 'Bajaj', is_active: true, vehicles_count: 0 }] } } as never)
})

describe('VehicleFormPage', () => {
  it('normalises the plate on blur and shows a server 422 on the plate field', async () => {
    vi.mocked(fleetApi.createVehicle).mockRejectedValue(axiosError(422, { message: 'x', errors: { plate_number: ['This plate number is already registered.'] } }))
    renderFleet(<VehicleFormPage />, '/fleet/new', '/fleet/new')
    await screen.findByRole('option', { name: 'Bajaj' })
    await userEvent.selectOptions(screen.getByLabelText(/vehicle type/i), '2')
    const plate = screen.getByLabelText(/plate number/i)
    await userEvent.type(plate, 'mc 123 abc')
    await userEvent.tab()
    expect(plate).toHaveValue('MC123ABC')
    await userEvent.click(screen.getByRole('button', { name: /save vehicle/i }))
    expect(await screen.findByText('This plate number is already registered.')).toBeInTheDocument()
    expect(fleetApi.createVehicle).toHaveBeenCalledWith(expect.objectContaining({ plate_number: 'MC123ABC', vehicle_type_id: 2 }))
  })
})
