import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { distributionsApi } from '@/api/distributions'
import ConfirmDistributionPage from './ConfirmDistributionPage'

vi.mock('@/api/distributions', async (orig) => {
  const actual = await orig<typeof import('@/api/distributions')>()
  return { ...actual, distributionsApi: { show: vi.fn(), confirm: vi.fn() } }
})

const dist = {
  id: 7, from_location_id: 1, to_location_id: 2, to_location_name: 'Shop A', distributed_by: 1, confirmed_by: null,
  status: 'pending', distributed_at: '2026-12-08T08:00:00Z', confirmed_at: null, notes: null,
  items: [
    { id: 11, product_id: 1, product_name: 'Braids', measure: 'piece', quantity_sent: '3.000', quantity_received: null },
    { id: 12, product_id: 2, product_name: 'Rice', measure: 'kg', quantity_sent: '2.750', quantity_received: null },
  ],
}

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <QueryClientProvider client={qc}>
      <MemoryRouter initialEntries={['/distributions/7/confirm']}>
        <Routes>
          <Route path="/distributions/:id/confirm" element={<ConfirmDistributionPage />} />
          <Route path="/distributions" element={<p>Distributions list</p>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  )
}

describe('ConfirmDistributionPage quantities', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(distributionsApi.show).mockResolvedValue({ data: { data: dist } } as never)
    vi.mocked(distributionsApi.confirm).mockResolvedValue({ data: { data: {} } } as never)
  })

  it('shows sent quantities per measure and accepts 2.5 received for kg', async () => {
    const user = userEvent.setup()
    renderPage()
    expect(await screen.findByText('2.75 kg')).toBeInTheDocument()
    expect(screen.getByText('3')).toBeInTheDocument()

    const rice = screen.getByLabelText('Received quantity for Rice')
    await user.clear(rice)
    await user.type(rice, '2.5')
    expect(screen.getByText('-0.25 kg')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Submit Verification' }))

    await vi.waitFor(() => expect(distributionsApi.confirm).toHaveBeenCalledWith(7, {
      items: [
        { distribution_item_id: 11, quantity_received: 3 },
        { distribution_item_id: 12, quantity_received: 2.5 },
      ],
    }))
  })

  it('refuses a fractional received quantity for a piece product', async () => {
    const user = userEvent.setup()
    renderPage()
    const braids = await screen.findByLabelText('Received quantity for Braids')
    await user.clear(braids)
    await user.type(braids, '1.5')
    await user.click(screen.getByRole('button', { name: 'Submit Verification' }))
    expect(screen.getByText('Braids: Quantity must be a whole number of 0 or more')).toBeInTheDocument()
    expect(distributionsApi.confirm).not.toHaveBeenCalled()
  })
})
