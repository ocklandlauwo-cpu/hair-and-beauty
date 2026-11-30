import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { platformApi } from '@/api/platform'
import PlansPage from './PlansPage'

vi.mock('@/api/platform', async (orig) => ({
  ...(await orig<typeof import('@/api/platform')>()),
  platformApi: { plans: vi.fn(), updatePlan: vi.fn() },
}))

const plans = [
  {
    id: 1, code: 'starter', name: 'Starter', monthly_price: '25000.00', annual_price: '287500.00',
    max_shops: 1, max_users: 3, max_products: 2000, sms_per_month: 0, features: [], is_active: true,
  },
  {
    id: 2, code: 'business', name: 'Business', monthly_price: '40000.00', annual_price: '460000.00',
    max_shops: 3, max_users: 10, max_products: null, sms_per_month: 40, features: ['bank_cash', 'attendance'], is_active: true,
  },
]

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={qc}><PlansPage /></QueryClientProvider>)
}

describe('PlansPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(platformApi.plans).mockResolvedValue({ data: { data: plans } } as never)
    vi.mocked(platformApi.updatePlan).mockResolvedValue({ data: { data: plans[1] } } as never)
  })

  it('shows a card per plan with human-readable feature labels', async () => {
    renderPage()
    const card = await screen.findByRole('group', { name: 'Business plan' })
    expect(within(card).getByLabelText('Bank & cash management')).toBeChecked()
    expect(within(card).getByLabelText("Sellers' attendance")).toBeChecked()
    expect(within(card).getByLabelText('Priority support')).not.toBeChecked()
    expect(within(card).getByText('business')).toBeInTheDocument()
  })

  it('save sends the edited prices, limits and features', async () => {
    renderPage()
    const user = userEvent.setup()
    const card = await screen.findByRole('group', { name: 'Business plan' })
    const monthly = within(card).getByLabelText('Monthly price (TZS)')
    await user.clear(monthly)
    await user.type(monthly, '45000')
    await user.click(within(card).getByLabelText('Stock purchase forecasting'))
    await user.click(within(card).getByRole('button', { name: /save/i }))
    await vi.waitFor(() => expect(platformApi.updatePlan).toHaveBeenCalledTimes(1))
    const [id, payload] = vi.mocked(platformApi.updatePlan).mock.calls[0]
    expect(id).toBe(2)
    expect(payload).toMatchObject({
      name: 'Business', monthly_price: 45000, annual_price: 460000, max_shops: 3, max_users: 10,
      max_products: null, sms_per_month: 40, is_active: true,
    })
    expect(payload.features.sort()).toEqual(['attendance', 'bank_cash', 'purchase_forecast'])
    expect(payload).not.toHaveProperty('code')
  })
})
