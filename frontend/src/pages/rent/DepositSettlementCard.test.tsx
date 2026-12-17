import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { rentApi, type RentAgreementDetail } from '@/api/rent'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import DepositSettlementCard from './DepositSettlementCard'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))
vi.mock('@/api/rent', async (orig) => ({ ...(await orig<typeof import('@/api/rent')>()), rentApi: { settleDeposit: vi.fn() } }))

const ended = { id: 4, status: 'ended', ends_on: '2026-12-10', deposit_amount: 200000, deposit_settlement: null } as unknown as RentAgreementDetail

describe('DepositSettlementCard', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks(); signInVehicle() })

  it('shows nothing when there is no deposit', () => {
    const { container } = renderFleet(<DepositSettlementCard agreement={{ ...ended, deposit_amount: 0 }} canManage />)
    expect(container.querySelector('section')).toBeNull()
  })

  it('asks for a reason when part is kept, then settles', async () => {
    vi.mocked(rentApi.settleDeposit).mockResolvedValue({ data: { data: ended } } as never)
    renderFleet(<DepositSettlementCard agreement={ended} canManage />)
    await userEvent.click(screen.getByRole('button', { name: 'Settle deposit' }))
    const amount = screen.getByLabelText('Refunded to the driver (TZS)')
    await userEvent.clear(amount)
    await userEvent.type(amount, '150000')
    expect(screen.getByLabelText('Reason for keeping 50,000')).toBeInTheDocument()
    await userEvent.click(screen.getAllByRole('button', { name: 'Settle deposit' }).at(-1)!)
    expect(screen.getByText('Say why part or all of the deposit is kept.')).toBeInTheDocument()
    expect(rentApi.settleDeposit).not.toHaveBeenCalled()

    await userEvent.type(screen.getByLabelText('Reason for keeping 50,000'), 'Broken mirror')
    await userEvent.click(screen.getAllByRole('button', { name: 'Settle deposit' }).at(-1)!)
    await waitFor(() => expect(rentApi.settleDeposit).toHaveBeenCalledWith(4, expect.objectContaining({ refunded: 150000, reason: 'Broken mirror' })))
  })

  it('shows a settled deposit, and offers no settling while active', () => {
    renderFleet(<DepositSettlementCard agreement={{ ...ended, deposit_settlement: { outcome: 'deducted', refunded: 150000, deducted: 50000, reason: 'Broken mirror', settled_on: '2026-12-12', by: 'Eli' } }} canManage />)
    expect(screen.getByText('Part refunded')).toBeInTheDocument()
    expect(screen.getByText('Reason: Broken mirror')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Settle deposit' })).toBeNull()
  })

  it('waits for the agreement to end', () => {
    renderFleet(<DepositSettlementCard agreement={{ ...ended, status: 'active', ends_on: null }} canManage />)
    expect(screen.getByText(/Settle it when the agreement ends/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Settle deposit' })).toBeNull()
  })
})
