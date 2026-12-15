import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { fleetApi } from '@/api/fleet'
import { signInVehicle, vehicleEntitlements } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import FleetPage from './FleetPage'

vi.mock('@/api/fleet', () => ({
  fleetApi: {
    listVehicles: vi.fn(),
    vehicleSummary: vi.fn(),
    listVehicleTypes: vi.fn(),
    createVehicleType: vi.fn(),
    updateVehicleType: vi.fn(),
    deleteVehicleType: vi.fn(),
  },
}))

const row = { id: 1, plate_number: 'MC123ABC', type: { id: 2, name: 'Bajaj' }, make: 'TVS', model: 'King', status: 'assigned', current_driver: { id: 9, full_name: 'Juma Ali' } }

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(fleetApi.listVehicles).mockResolvedValue({ data: { data: [row], meta: { current_page: 1, last_page: 1, per_page: 15, total: 1 } } } as never)
  vi.mocked(fleetApi.vehicleSummary).mockResolvedValue({
    data: { data: { by_status: { available: 3, assigned: 1, maintenance: 0, accident: 0, stolen: 0, disposed: 0 }, without_driver: 4, limit: { max: 5, used: 4 } } },
  } as never)
  vi.mocked(fleetApi.listVehicleTypes).mockResolvedValue({ data: { data: [{ id: 2, name: 'Bajaj', is_active: true, vehicles_count: 1 }] } } as never)
})

describe('FleetPage', () => {
  it('shows total arrears and drivers behind only when the summary has rent', async () => {
    signInVehicle()
    renderFleet(<FleetPage />)
    expect(await screen.findByText(/without driver: 4/i)).toBeInTheDocument()
    expect(screen.queryByText(/total arrears/i)).toBeNull()

    vi.mocked(fleetApi.vehicleSummary).mockResolvedValue({
      data: { data: { by_status: { available: 3, assigned: 1, maintenance: 0, accident: 0, stolen: 0, disposed: 0 }, without_driver: 4, limit: null,
        rent: { total_arrears: 120000, arrears_from_ended: 0, drivers_behind: 2 } } },
    } as never)
    renderFleet(<FleetPage />)
    expect(await screen.findByText('Total arrears: 120,000')).toBeInTheDocument()
    expect(screen.getByText('Drivers behind: 2')).toBeInTheDocument()
  })

  it('lists vehicles and the summary, and filters call the API with params', async () => {
    signInVehicle()
    renderFleet(<FleetPage />)
    expect(await screen.findByText('MC123ABC')).toBeInTheDocument()
    expect(screen.getByText('Juma Ali')).toBeInTheDocument()
    expect(await screen.findByText(/without driver: 4/i)).toBeInTheDocument()

    await userEvent.selectOptions(screen.getByLabelText(/^status$/i), 'maintenance')
    await waitFor(() => expect(fleetApi.listVehicles).toHaveBeenLastCalledWith(expect.objectContaining({ status: 'maintenance' })))
    await userEvent.selectOptions(await screen.findByLabelText(/^type$/i), '2')
    await waitFor(() => expect(fleetApi.listVehicles).toHaveBeenLastCalledWith(expect.objectContaining({ status: 'maintenance', type_id: 2 })))
    await userEvent.type(screen.getByPlaceholderText(/search/i), 'mc1')
    await waitFor(() => expect(fleetApi.listVehicles).toHaveBeenLastCalledWith(expect.objectContaining({ search: 'mc1' })))
  })

  it('disables Add vehicle with the limit message when the plan is full', async () => {
    signInVehicle(undefined, vehicleEntitlements({ limits: { vehicles: { max: 2, used: 2 }, users: { max: 3, used: 1 } } }))
    renderFleet(<FleetPage />)
    await screen.findByText('MC123ABC')
    expect(screen.getByRole('button', { name: /add vehicle/i })).toBeDisabled()
    expect(screen.getAllByText('Your plan allows 2 vehicles. Contact Biashara Kidigit to add more.').length).toBeGreaterThan(0)
  })

  it('shows Add vehicle as a link when allowed', async () => {
    signInVehicle()
    renderFleet(<FleetPage />)
    expect(await screen.findByRole('link', { name: /add vehicle/i })).toHaveAttribute('href', '/fleet/new')
  })

  it('hides Add vehicle for a read-only role', async () => {
    signInVehicle(['fleet.view'])
    renderFleet(<FleetPage />)
    await screen.findByText('MC123ABC')
    expect(screen.queryByText(/add vehicle/i)).toBeNull()
  })
})
