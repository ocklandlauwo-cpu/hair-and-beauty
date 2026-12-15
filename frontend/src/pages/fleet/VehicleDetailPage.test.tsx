import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import { fleetApi } from '@/api/fleet'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import VehicleDetailPage from './VehicleDetailPage'

// Rent has its own tests (RentCard.test.tsx); keep these V1 tests off the network.
vi.mock('@/components/fleet/RentCard', () => ({ default: () => null }))
vi.mock('@/api/fleet', () => ({
  fleetApi: { getVehicle: vi.fn(), listDocuments: vi.fn(), deleteVehicle: vi.fn(), changeVehicleStatus: vi.fn(), fetchDocumentFile: vi.fn() },
}))

const vehicle = {
  id: 3, plate_number: 'MC123ABC', type: { id: 2, name: 'Bajaj' }, vehicle_type_id: 2, make: 'TVS', model: 'King', status: 'assigned',
  current_driver: { id: 9, full_name: 'Juma Ali' }, year: 2020, colour: null, chassis_number: null, engine_number: null, purchase_date: null,
  purchase_cost: null, notes: null, created_at: null,
  status_changes: [{ id: 1, from_status: 'available', to_status: 'assigned', reason: null, changed_by: { id: 1, name: 'Boss' }, created_at: '2026-12-01T10:00:00Z' }],
  assignments: [{ id: 4, driver: { id: 9, full_name: 'Juma Ali' }, starts_on: '2026-12-01', ends_on: null, end_reason: null }],
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(fleetApi.getVehicle).mockResolvedValue({ data: { data: vehicle } } as never)
  vi.mocked(fleetApi.listDocuments).mockResolvedValue({ data: { data: [] } } as never)
})

describe('VehicleDetailPage', () => {
  it('manager sees edit, change status and upload; driver is a link', async () => {
    signInVehicle()
    renderFleet(<VehicleDetailPage />, '/fleet/3', '/fleet/:id')
    expect(await screen.findByRole('heading', { name: /MC123ABC/ })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /change status/i })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /edit/i })).toBeInTheDocument()
    expect(await screen.findByRole('button', { name: /upload/i })).toBeInTheDocument()
    expect(screen.getAllByRole('link', { name: 'Juma Ali' })[0]).toHaveAttribute('href', '/drivers/9')
  })

  it('read-only role sees no Edit, Change status or Upload', async () => {
    signInVehicle(['fleet.view'])
    renderFleet(<VehicleDetailPage />, '/fleet/3', '/fleet/:id')
    await screen.findByRole('heading', { name: /MC123ABC/ })
    await screen.findByText(/no documents/i)
    expect(screen.queryByRole('button', { name: /change status/i })).toBeNull()
    expect(screen.queryByRole('link', { name: /edit/i })).toBeNull()
    expect(screen.queryByRole('button', { name: /upload/i })).toBeNull()
  })
})
