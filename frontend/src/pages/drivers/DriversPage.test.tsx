import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import { fleetApi } from '@/api/fleet'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import DriversPage from './DriversPage'

vi.mock('@/api/fleet', () => ({ fleetApi: { listDrivers: vi.fn() } }))

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(fleetApi.listDrivers).mockResolvedValue({
    data: {
      data: [{ id: 1, full_name: 'Juma Ali', phone: '255712345678', status: 'active', current_vehicle: { id: 3, plate_number: 'MC123ABC' } }],
      meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 },
    },
  } as never)
})

describe('DriversPage', () => {
  it('lists drivers with their vehicle and offers Add driver to managers', async () => {
    signInVehicle()
    renderFleet(<DriversPage />, '/drivers', '/drivers')
    expect(await screen.findByRole('link', { name: 'Juma Ali' })).toHaveAttribute('href', '/drivers/1')
    expect(screen.getByRole('link', { name: 'MC123ABC' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /add driver/i })).toBeInTheDocument()
  })

  it('hides Add driver from a read-only role', async () => {
    signInVehicle(['fleet.view'])
    renderFleet(<DriversPage />, '/drivers', '/drivers')
    await screen.findByRole('link', { name: 'Juma Ali' })
    expect(screen.queryByRole('link', { name: /add driver/i })).toBeNull()
  })
})
