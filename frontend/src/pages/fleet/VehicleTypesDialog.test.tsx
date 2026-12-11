import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { toast } from 'sonner'
import { fleetApi } from '@/api/fleet'
import { renderFleet } from '@/test/fleetTestUtils'
import VehicleTypesDialog from './VehicleTypesDialog'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn() } }))
vi.mock('@/api/fleet', () => ({
  fleetApi: { listVehicleTypes: vi.fn(), createVehicleType: vi.fn(), updateVehicleType: vi.fn(), deleteVehicleType: vi.fn() },
}))

beforeEach(() => vi.clearAllMocks())

describe('VehicleTypesDialog', () => {
  it('deactivates a type by sending only is_active, and confirms', async () => {
    vi.mocked(fleetApi.listVehicleTypes).mockResolvedValue({ data: { data: [{ id: 3, name: 'Truck', is_active: true, vehicles_count: 0 }] } } as never)
    vi.mocked(fleetApi.updateVehicleType).mockResolvedValue({ data: { data: {} } } as never)
    renderFleet(<VehicleTypesDialog canManage onClose={() => {}} />)
    await userEvent.click(await screen.findByRole('button', { name: 'Deactivate' }))
    expect(fleetApi.updateVehicleType).toHaveBeenCalledWith(3, { is_active: false })
    await vi.waitFor(() => expect(toast.success).toHaveBeenCalledWith('Vehicle type updated.'))
  })
})
