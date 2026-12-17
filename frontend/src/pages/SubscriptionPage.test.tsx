import { describe, it, expect, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import SubscriptionPage from './SubscriptionPage'
import { AuthProvider } from '@/contexts/AuthContext'
import { makeEntitlements, signIn } from '@/test/entitlements'
import { locationsApi } from '@/api/locations'

vi.mock('@/api/business', () => ({
  businessApi: {
    subscription: vi.fn(() => Promise.resolve({ data: {
      plan: { code: 'business', name: 'Business', max_shops: 3, max_users: 10, max_products: 10000, sms_per_month: 40 },
      access: { status: 'active', ends_at: '2027-11-25', grace_ends_at: '2027-12-02', days_left: 300 },
      entries: [
        { type: 'subscription', plan_name: 'Business', billing_cycle: 'annual', addon_type: null, addon_quantity: null,
          period_start: '2026-11-26', period_end: '2027-11-25', amount: '460000.00', paid_at: '2026-11-26', note: 'Paid in full' },
      ],
    } })),
  },
}))
vi.mock('@/api/locations', () => ({
  locationsApi: {
    list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 1, name: 'Main Store', type: 'store', is_active: true }] } })),
    create: vi.fn(() => Promise.resolve({ data: { data: { id: 2, name: 'Kariakoo', type: 'shop', is_active: true } } })),
  },
}))

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><SubscriptionPage /></AuthProvider></QueryClientProvider>)
}

describe('SubscriptionPage', () => {
  it('renders plan, end date and history', async () => {
    renderPage()
    await vi.waitFor(() => expect(screen.getByTestId('plan-name')).toHaveTextContent('Business'))
    expect(screen.getByTestId('ends-at')).toHaveTextContent('2027-11-25')
    expect(await screen.findByText('Paid in full')).toBeInTheDocument()
    expect(await screen.findByText('Main Store')).toBeInTheDocument()
  })

  it('shows Unlimited when the plan has no product limit', async () => {
    const { businessApi } = await import('@/api/business')
    const base = (await businessApi.subscription()).data
    vi.mocked(businessApi.subscription).mockResolvedValueOnce({ data: { ...base, plan: { ...base.plan!, max_products: null } } } as never)
    renderPage()
    expect(await screen.findByText('Unlimited')).toBeInTheDocument()
  })

  it('adds a shop', async () => {
    renderPage()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: /add shop/i }))
    await user.type(screen.getByLabelText(/shop name/i), 'Kariakoo')
    await user.click(screen.getByRole('button', { name: /^save$/i }))
    await vi.waitFor(() => expect(locationsApi.create).toHaveBeenCalledWith('Kariakoo'))
  })

  it('explains the trial limits while a trial is capped', async () => {
    signIn('admin', makeEntitlements({ trial_capped_to: 'Starter' }))
    renderPage()
    expect(await screen.findByRole('note')).toHaveTextContent('Until your first payment, limits are those of the Starter plan.')
    localStorage.clear()
  })
})
