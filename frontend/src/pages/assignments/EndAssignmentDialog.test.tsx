import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { fleetApi } from '@/api/fleet'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import EndAssignmentDialog from './EndAssignmentDialog'

vi.mock('@/api/fleet', () => ({ fleetApi: { endAssignment: vi.fn() } }))

const assignment = { id: 4, vehicle: { id: 1, plate_number: 'MC111AAA' }, driver: { id: 10, full_name: 'Free Driver' }, starts_on: '2026-01-01', ends_on: null, end_reason: null }

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  signInVehicle()
})

describe('EndAssignmentDialog', () => {
  it('requires a reason', async () => {
    renderFleet(<EndAssignmentDialog assignment={assignment} onClose={() => {}} />)
    await userEvent.click(screen.getByRole('button', { name: /end assignment/i }))
    expect(fleetApi.endAssignment).not.toHaveBeenCalled()
    expect(screen.getByText('Enter the reason.')).toBeInTheDocument()
  })

  it('sends the date and reason', async () => {
    vi.mocked(fleetApi.endAssignment).mockResolvedValue({ data: { data: assignment } } as never)
    const onClose = vi.fn()
    renderFleet(<EndAssignmentDialog assignment={assignment} onClose={onClose} />)
    await userEvent.type(screen.getByLabelText(/reason/i), 'Returned')
    await userEvent.click(screen.getByRole('button', { name: /end assignment/i }))
    expect(fleetApi.endAssignment).toHaveBeenCalledWith(4, expect.objectContaining({ reason: 'Returned', ends_on: expect.stringMatching(/^\d{4}-\d{2}-\d{2}$/) }))
  })

  it('refuses a return mileage below the handover reading, then sends the return reading', async () => {
    vi.mocked(fleetApi.endAssignment).mockResolvedValue({ data: { data: assignment } } as never)
    renderFleet(<EndAssignmentDialog assignment={{ ...assignment, start_mileage: 12500 }} onClose={() => {}} />)
    expect(screen.getByText('Handover reading: 12,500 km')).toBeInTheDocument()
    await userEvent.type(screen.getByLabelText(/reason/i), 'Returned')
    await userEvent.type(screen.getByLabelText('Mileage at return (km)'), '12000')
    await userEvent.click(screen.getByRole('button', { name: /end assignment/i }))
    expect(screen.getByText('The return mileage cannot be below the handover mileage (12,500 km).')).toBeInTheDocument()
    expect(fleetApi.endAssignment).not.toHaveBeenCalled()

    await userEvent.clear(screen.getByLabelText('Mileage at return (km)'))
    await userEvent.type(screen.getByLabelText('Mileage at return (km)'), '13800')
    await userEvent.type(screen.getByLabelText('Condition at return'), 'Front tyre worn.')
    await userEvent.click(screen.getByRole('button', { name: /end assignment/i }))
    expect(fleetApi.endAssignment).toHaveBeenCalledWith(4, expect.objectContaining({ end_mileage: 13800, end_condition: 'Front tyre worn.' }))
  })
})
