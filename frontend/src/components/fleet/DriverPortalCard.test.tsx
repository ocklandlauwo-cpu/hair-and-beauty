import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { fleetApi, type DriverDetail } from '@/api/fleet'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import DriverPortalCard from './DriverPortalCard'

vi.mock('@/api/fleet', async (orig) => ({
  ...(await orig<typeof import('@/api/fleet')>()),
  fleetApi: { setPortalPin: vi.fn(), disablePortal: vi.fn() },
}))

const driver = (over: Partial<DriverDetail> = {}) => ({
  id: 9, full_name: 'Asha', phone: '255712000001', status: 'active', current_vehicle: null,
  portal: { enabled: false, pin_set_at: null, last_login_at: null, locked_until: null },
  ...over,
}) as unknown as DriverDetail

beforeEach(() => { localStorage.clear(); vi.clearAllMocks(); signInVehicle() })

describe('DriverPortalCard', () => {
  it('sets a PIN and shows it once with the portal link', async () => {
    vi.mocked(fleetApi.setPortalPin).mockResolvedValue({ data: { data: { pin: '042917', portal_path: '/driver/fleet-a', portal: { enabled: true, pin_set_at: null, last_login_at: null, locked_until: null } } } } as never)
    renderFleet(<DriverPortalCard driver={driver()} />, '/drivers/9', '/drivers/:id')
    expect(screen.getByText('Off')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Set PIN' }))
    await waitFor(() => expect(fleetApi.setPortalPin).toHaveBeenCalledWith(9))
    expect(await screen.findByText('042917')).toBeInTheDocument()
    expect(screen.getByText(/\/driver\/fleet-a$/)).toBeInTheDocument()
  })

  it('offers Reset and Turn off when on, and nothing without drivers.manage', async () => {
    renderFleet(<DriverPortalCard driver={driver({ portal: { enabled: true, pin_set_at: '2026-12-16T09:00:00+03:00', last_login_at: null, locked_until: null } })} />, '/drivers/9', '/drivers/:id')
    expect(screen.getByRole('button', { name: 'Reset PIN' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Turn off' })).toBeInTheDocument()
  })

  it('hides the buttons from a role without drivers.manage', () => {
    signInVehicle(['fleet.view'])
    renderFleet(<DriverPortalCard driver={driver()} />, '/drivers/9', '/drivers/:id')
    expect(screen.queryByRole('button', { name: 'Set PIN' })).toBeNull()
  })
})
