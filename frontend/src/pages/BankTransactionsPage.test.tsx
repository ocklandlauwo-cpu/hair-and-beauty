import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import BankTransactionsPage from './BankTransactionsPage'
import BankDetailsCard from '@/components/BankDetailsCard'
import { bankApi } from '@/api/bank'

vi.mock('@/api/bank', () => ({ bankApi: { transactions: vi.fn(), summary: vi.fn(), recordWithdrawal: vi.fn(), recordManualDeposit: vi.fn() } }))

const meta = { money_in: '15000.00', money_out: '4000.00', net: '11000.00', current_page: 1, last_page: 1, per_page: 50, total: 2 }
const rows = [
  { direction: 'out', id: 7, date: '2026-12-10', amount: '4000.00', description: 'Supplier payment', channel: null, slip_reference: null, location_id: null, location_name: null, by_name: 'Eli' },
  { direction: 'in', id: 3, date: '2026-12-09', amount: '15000.00', description: 'Cash', channel: 'cash', slip_reference: 'S-1', location_id: 1, location_name: 'GOBA', by_name: 'Eli' },
]
const withdrawals = [1, 2, 3, 4, 5].map(i => ({ id: i, amount: '100.00', withdrawal_date: `2026-12-0${i}`, reason: `W${i}` }))

function renderWith(ui: React.ReactNode, path = '/bank') {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><MemoryRouter initialEntries={[path]}>{ui}</MemoryRouter></QueryClientProvider>)
}

beforeEach(() => {
  vi.mocked(bankApi.transactions).mockReset().mockResolvedValue({ data: { data: rows, meta } } as never)
  vi.mocked(bankApi.summary).mockResolvedValue({ data: { data: { money_in: '15000', money_out: '4000', current_amount: '11000', recent_withdrawals: withdrawals } } } as never)
})

describe('BankTransactionsPage', () => {
  it('lists money in and money out with range totals', async () => {
    renderWith(<BankTransactionsPage />)
    expect(await screen.findByText('Supplier payment')).toBeInTheDocument()
    expect(screen.getByText('GOBA')).toBeInTheDocument()
    expect(screen.getByText('Slip S-1')).toBeInTheDocument()
    expect(screen.getByText('+TZS 15,000')).toBeInTheDocument()
    expect(screen.getByText('TZS 11,000', { selector: 'p.text-lg' })).toBeInTheDocument()
  })

  it('refetches with the chosen direction and date range', async () => {
    renderWith(<BankTransactionsPage />)
    await screen.findByText('Supplier payment')
    fireEvent.click(screen.getByRole('button', { name: 'Money out' }))
    await waitFor(() => expect(bankApi.transactions).toHaveBeenLastCalledWith(expect.objectContaining({ direction: 'out', page: 1 })))
    fireEvent.change(screen.getByLabelText('From'), { target: { value: '2026-12-01' } })
    await waitFor(() => expect(bankApi.transactions).toHaveBeenLastCalledWith(expect.objectContaining({ from: '2026-12-01', direction: 'out' })))
  })

  it('opens the withdrawal form from the page', async () => {
    renderWith(<BankTransactionsPage />)
    fireEvent.click(screen.getByRole('button', { name: /Record withdrawal/ }))
    expect(screen.getByRole('dialog', { name: 'Record bank withdrawal' })).toBeInTheDocument()
  })

  it('records a deposit with amount, date and reason', async () => {
    vi.mocked(bankApi.recordManualDeposit).mockResolvedValue({ data: { data: { id: 1 } } } as never)
    renderWith(<BankTransactionsPage />)
    fireEvent.click(screen.getByRole('button', { name: /Record deposit/ }))
    const dialog = screen.getByRole('dialog', { name: 'Record bank deposit' })
    expect(dialog).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText('Amount (TZS)'), { target: { value: '250000' } })
    fireEvent.change(screen.getByLabelText('Date'), { target: { value: '2026-12-10' } })
    fireEvent.change(screen.getByLabelText('Reason'), { target: { value: 'Owner capital' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save Deposit' }))
    await waitFor(() => expect(bankApi.recordManualDeposit).toHaveBeenCalledWith({ amount: 250000, deposit_date: '2026-12-10', reason: 'Owner capital' }))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(bankApi.recordWithdrawal).not.toHaveBeenCalled()
  })

  it('opens the form named in ?record= on arrival', async () => {
    renderWith(<BankTransactionsPage />, '/bank?record=deposit')
    expect(screen.getByRole('dialog', { name: 'Record bank deposit' })).toBeInTheDocument()
  })

  it('marks a manual deposit in the list', async () => {
    vi.mocked(bankApi.transactions).mockResolvedValue({ data: { data: [
      { direction: 'in', source: 'manual', id: 9, date: '2026-12-11', amount: '250000.00', description: 'Owner capital', channel: null, slip_reference: null, location_id: null, location_name: null, by_name: 'Eli' },
    ], meta } } as never)
    renderWith(<BankTransactionsPage />)
    expect(await screen.findByText('Owner capital')).toBeInTheDocument()
    expect(screen.getByText('Recorded deposit')).toBeInTheDocument()
  })
})

describe('BankDetailsCard', () => {
  it('shows only the three latest withdrawals and links to the transactions page', async () => {
    renderWith(<BankDetailsCard />)
    expect(await screen.findByText(/W1/)).toBeInTheDocument()
    expect(screen.getByText(/W3/)).toBeInTheDocument()
    expect(screen.queryByText(/W4/)).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Record withdrawal/ })).toHaveAttribute('href', '/bank?record=withdrawal')
    expect(screen.getByRole('link', { name: /Record deposit/ })).toHaveAttribute('href', '/bank?record=deposit')
  })
})
