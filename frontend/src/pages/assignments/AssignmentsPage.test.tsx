import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { fleetApi } from '@/api/fleet'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import AssignmentsPage from './AssignmentsPage'

vi.mock('@/api/fleet', () => ({ fleetApi: { listAssignments: vi.fn(), listVehicles: vi.fn(), listDrivers: vi.fn() } }))

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(fleetApi.listAssignments).mockImplementation((p = {}) => Promise.resolve({
    data: {
      data: [{ id: 4, vehicle: { id: 1, plate_number: p.open === 0 ? 'OLD999' : 'MC111AAA' }, driver: { id: 10, full_name: 'Free Driver' }, starts_on: '2026-01-01', ends_on: p.open === 0 ? '2026-02-01' : null, end_reason: p.open === 0 ? 'Returned' : null }],
      meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 },
    },
  }) as never)
})

describe('AssignmentsPage', () => {
  it('shows current assignments with End and Assign driver for managers, history on the other tab', async () => {
    signInVehicle()
    renderFleet(<AssignmentsPage />, '/assignments', '/assignments')
    expect(await screen.findByText('MC111AAA')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /^end$/i })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /assign driver/i })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: /history/i }))
    expect(await screen.findByText('OLD999')).toBeInTheDocument()
    expect(screen.getByText('Returned')).toBeInTheDocument()
    expect(fleetApi.listAssignments).toHaveBeenCalledWith(expect.objectContaining({ open: 0 }))
  })

  it('shows no write buttons to a read-only role', async () => {
    signInVehicle(['fleet.view'])
    renderFleet(<AssignmentsPage />, '/assignments', '/assignments')
    await screen.findByText('MC111AAA')
    expect(screen.queryByRole('button', { name: /^end$/i })).toBeNull()
    expect(screen.queryByRole('button', { name: /assign driver/i })).toBeNull()
  })
})
