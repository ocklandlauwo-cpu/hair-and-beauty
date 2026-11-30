import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { platformApi } from '@/api/platform'
import RevenuePage from './RevenuePage'

vi.mock('@/api/platform', async (orig) => ({
  ...(await orig<typeof import('@/api/platform')>()),
  platformApi: { revenue: vi.fn(), businesses: vi.fn() },
}))

class RO { observe() {} unobserve() {} disconnect() {} }
vi.stubGlobal('ResizeObserver', RO)

const revenue = {
  totals: { this_month: 862500, last_month: 40000, this_year: 1250000 },
  by_month: [{ month: '2026-10', amount: 40000 }, { month: '2026-11', amount: 862500 }],
  payments: [
    { id: 1, business: { id: 1, name: 'Hair & Beauty' }, type: 'subscription', amount: 862500, payment_method: 'mpesa', payment_reference: 'MP123', paid_at: '2026-11-26' },
  ],
  expiring: [{ id: 5, name: 'Salon Bella', ends_at: '2026-12-10', days_left: 10 }],
}

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={qc}><MemoryRouter><RevenuePage /></MemoryRouter></QueryClientProvider>)
}

describe('RevenuePage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(platformApi.revenue).mockResolvedValue({ data: { data: revenue } } as never)
    vi.mocked(platformApi.businesses).mockResolvedValue({ data: { data: [{ id: 1, name: 'Hair & Beauty' }] } } as never)
  })

  it('renders totals as TZS, the payments table and the expiring list', async () => {
    renderPage()
    expect(await screen.findByText('TZS 862,500', { selector: 'p' })).toBeInTheDocument()
    expect(screen.getByText('TZS 1,250,000')).toBeInTheDocument()
    expect(screen.getByText('TZS 40,000', { selector: 'p' })).toBeInTheDocument()
    expect(screen.getByText('MP123')).toBeInTheDocument()
    const list = screen.getByRole('list', { name: 'Expiring soon' })
    expect(within(list).getByRole('link', { name: 'Salon Bella' })).toHaveAttribute('href', '/platform/businesses/5')
    expect(within(list).getByText(/10 days left/)).toBeInTheDocument()
    expect(screen.getByRole('table', { name: 'Revenue by month' })).toBeInTheDocument()
    expect(screen.getByText('Nov 2026')).toBeInTheDocument()
  })

  it('describes grace and last-day businesses instead of negative days left', async () => {
    vi.mocked(platformApi.revenue).mockResolvedValue({ data: { data: { ...revenue, expiring: [
      { id: 6, name: 'Grace Salon', ends_at: '2026-11-27', days_left: -3 },
      { id: 7, name: 'Today Salon', ends_at: '2026-11-30', days_left: 0 },
      { id: 8, name: 'One Salon', ends_at: '2026-12-01', days_left: 1 },
    ] } } } as never)
    renderPage()
    const list = await screen.findByRole('list', { name: 'Expiring soon' })
    expect(within(list).getByText(/ended 3 days ago \(grace\)/)).toBeInTheDocument()
    expect(within(list).getByText(/ends today/)).toBeInTheDocument()
    expect(within(list).getByText(/1 day left/)).toBeInTheDocument()
    expect(within(list).queryByText(/-3 days/)).not.toBeInTheDocument()
  })

  it('filters payments by date range and business', async () => {
    renderPage()
    await screen.findByText('MP123')
    const user = userEvent.setup()
    await user.type(screen.getByLabelText('From'), '2026-11-01')
    await vi.waitFor(() => expect(platformApi.revenue).toHaveBeenLastCalledWith({ from: '2026-11-01' }))
    await user.selectOptions(screen.getByLabelText('Business'), '1')
    await vi.waitFor(() => expect(platformApi.revenue).toHaveBeenLastCalledWith({ from: '2026-11-01', business_id: 1 }))
  })
})
