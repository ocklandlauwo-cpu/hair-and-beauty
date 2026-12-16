import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import { rentApi, type RentListResponse, type RentRow } from '@/api/rent'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import RentCard from './RentCard'

vi.mock('@/api/rent', async (orig) => ({
  ...(await orig<typeof import('@/api/rent')>()),
  rentApi: { listAgreements: vi.fn(), createAgreement: vi.fn() },
}))

const row = (over: Partial<RentRow>): RentRow => ({
  id: 1, status: 'active', starts_on: '2026-12-01', ends_on: null,
  driver: { id: 10, full_name: 'Asha', phone: null }, vehicle: { id: 5, plate_number: 'MC123' },
  current_term: { amount: 70000, frequency: 'weekly', due_weekday: 6, grace_days: 0 },
  due_to_date: 140000, paid: 70000, arrears: 70000, ahead: 0, days_overdue: 2, pending: 0, pending_count: 0, kind: 'rent', contract: null, ...over,
})
const respond = (r: Partial<RentListResponse>) =>
  vi.mocked(rentApi.listAgreements).mockResolvedValue({ data: { data: [], totals: {}, without_agreement: [], ...r } } as never)

beforeEach(() => { localStorage.clear(); vi.clearAllMocks(); signInVehicle() })

describe('RentCard', () => {
  it('shows the current rent, arrears, a link and past arrears', async () => {
    respond({ data: [row({}), row({ id: 2, status: 'ended', starts_on: '2026-10-01', ends_on: '2026-11-01', vehicle: { id: 6, plate_number: 'T9' }, arrears: 15000 })] })
    renderFleet(<RentCard driverId={10} />)
    expect(await screen.findByText('70,000 / week (Sat)')).toBeInTheDocument()
    expect(screen.getByText('Arrears 70,000')).toHaveClass('text-red-600')
    expect(screen.getByRole('link', { name: 'View rent' })).toHaveAttribute('href', '/rent/1')
    expect(screen.getByText('Owes 15,000')).toBeInTheDocument()
    expect(rentApi.listAgreements).toHaveBeenCalledWith({ status: 'all', driver_id: 10 })
  })

  it('shows "No rent agreement" with Add when this vehicle has an open assignment without one', async () => {
    respond({ without_agreement: [
      { assignment_id: 3, vehicle: { id: 99, plate_number: 'OTHER' }, driver: { id: 1, full_name: 'X' }, starts_on: '2026-12-01' },
      { assignment_id: 4, vehicle: { id: 5, plate_number: 'MC123' }, driver: { id: 10, full_name: 'Asha' }, starts_on: '2026-12-01' },
    ] })
    renderFleet(<RentCard vehicleId={5} />)
    expect(await screen.findByText('No rent agreement')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Add agreement' })).toBeInTheDocument()
  })

  it('renders nothing without rent.view', () => {
    signInVehicle(['fleet.view'])
    const { container } = renderFleet(<RentCard vehicleId={5} />)
    expect(container).toBeEmptyDOMElement()
    expect(rentApi.listAgreements).not.toHaveBeenCalled()
  })
})
