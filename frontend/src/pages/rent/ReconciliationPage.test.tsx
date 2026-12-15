import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { rentApi, type ReconciliationReport, type ReconciliationRow } from '@/api/rent'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import ReconciliationPage, { presetRange } from './ReconciliationPage'

vi.mock('@/api/rent', async (orig) => ({
  ...(await orig<typeof import('@/api/rent')>()),
  rentApi: { reconciliationReport: vi.fn(), listReconciliations: vi.fn(), closeReconciliation: vi.fn(), reopenReconciliation: vi.fn() },
}))

const report = (over: Partial<ReconciliationReport> = {}): ReconciliationReport => ({
  from: '2026-12-14', to: '2026-12-15', expected: 40000, collected: 25000,
  by_method: [
    { method: 'cash', name: 'Cash', count: 1, amount: 10000 },
    { method: 'nmb', name: 'NMB', count: 1, amount: 15000 },
  ],
  pending: { count: 1, amount: 7000 }, voided: { count: 0, amount: 0 }, difference: -15000, closed: null, overlaps: [],
  ...over,
})

const closedRow: ReconciliationRow = {
  id: 9, from: '2026-12-01', to: '2026-12-07', expected: 70000, collected: 60000,
  by_method: [{ method: 'cash', name: 'Cash', count: 3, amount: 60000 }], counted: { cash: 59000 }, counted_total: 59000,
  pending_amount: 0, notes: 'Short 1000', closed_by: { id: 1, name: 'Owner' }, closed_at: '2026-12-08T09:00:00+03:00',
  reopened_by: null, reopened_at: null, reopen_reason: null,
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  signInVehicle()
  vi.mocked(rentApi.reconciliationReport).mockResolvedValue({ data: { data: report() } } as never)
  vi.mocked(rentApi.listReconciliations).mockResolvedValue({ data: { data: [closedRow] } } as never)
})

const render = () => renderFleet(<ReconciliationPage />, '/rent/reconciliation', '/rent/reconciliation')

describe('presetRange', () => {
  it('starts the week on Monday and gives last month whole', () => {
    expect(presetRange('week', '2026-12-17')).toEqual({ from: '2026-12-14', to: '2026-12-17' }) // a Thursday
    expect(presetRange('week', '2026-12-14')).toEqual({ from: '2026-12-14', to: '2026-12-14' })
    expect(presetRange('month', '2026-12-17')).toEqual({ from: '2026-12-01', to: '2026-12-17' })
    expect(presetRange('last-month', '2026-03-10')).toEqual({ from: '2026-02-01', to: '2026-02-28' })
  })
})

describe('ReconciliationPage', () => {
  it('shows the figures and the difference per method as counted amounts are typed', async () => {
    render()
    expect(await screen.findByText('Cash')).toBeInTheDocument()
    expect(screen.getAllByText('Expected').find(el => el.tagName === 'P')!.nextSibling).toHaveTextContent('40,000')
    expect(screen.getByText('Collected − expected').nextSibling).toHaveTextContent('-15,000')
    await userEvent.type(screen.getByLabelText('Counted Cash'), '9500')
    expect(await screen.findByText('-500')).toBeInTheDocument()
  })

  it('closes the period with the counted amounts and notes', async () => {
    vi.mocked(rentApi.closeReconciliation).mockResolvedValue({ data: { data: closedRow } } as never)
    render()
    await userEvent.type(await screen.findByLabelText('Counted Cash'), '9500')
    await userEvent.type(screen.getByLabelText('Notes (optional)'), 'Short 500')
    await userEvent.click(screen.getByRole('button', { name: 'Close period' }))
    await waitFor(() => expect(rentApi.closeReconciliation).toHaveBeenCalledWith(expect.objectContaining({
      counted: { cash: 9500, nmb: null }, notes: 'Short 500',
    })))
  })

  it('shows a closed period as closed, without inputs, and reopens with a reason', async () => {
    vi.mocked(rentApi.reconciliationReport).mockResolvedValue({ data: { data: report({ closed: closedRow, overlaps: [closedRow] }) } } as never)
    vi.mocked(rentApi.reopenReconciliation).mockResolvedValue({ data: { data: closedRow } } as never)
    render()
    expect(await screen.findByText(/Closed by Owner on 2026-12-08\. Payments dated in this period are locked/)).toBeInTheDocument()
    expect(screen.queryByLabelText('Counted Cash')).toBeNull()
    expect(screen.queryByRole('button', { name: 'Close period' })).toBeNull()

    await userEvent.click(screen.getByRole('button', { name: 'Reopen' }))
    await userEvent.type(screen.getByLabelText('Reason'), 'Late M-Pesa')
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Reopen' }))
    await waitFor(() => expect(rentApi.reopenReconciliation).toHaveBeenCalledWith(9, 'Late M-Pesa'))
  })

  it('lets a rent.view-only user read but not close', async () => {
    signInVehicle(['fleet.view', 'rent.view'])
    render()
    expect(await screen.findByText('Cash')).toBeInTheDocument()
    expect(screen.queryByLabelText('Counted Cash')).toBeNull()
    expect(screen.queryByRole('button', { name: 'Close period' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Reopen' })).toBeNull()
  })
})
