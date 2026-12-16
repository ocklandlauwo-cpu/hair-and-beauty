import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { platformApi } from '@/api/platform'
import BusinessesPage from './BusinessesPage'

vi.mock('@/api/platform', async (orig) => ({
  ...(await orig<typeof import('@/api/platform')>()),
  platformApi: { businesses: vi.fn() },
}))

const row = {
  id: 1, name: 'Hair & Beauty Intelligence', slug: 'hair-beauty', industry: 'beauty', business_type: 'retail', owner_name: 'SmartOne Company',
  phone: '0712', plan: { id: 3, code: 'professional', name: 'Professional' }, is_active: true, users_count: 4,
  access: { status: 'active', ends_at: '2027-11-25', grace_ends_at: '2027-12-02', days_left: 362 },
}

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={qc}><MemoryRouter><BusinessesPage /></MemoryRouter></QueryClientProvider>)
}

describe('BusinessesPage', () => {
  beforeEach(() => vi.clearAllMocks())

  it('lists businesses with owner, plan, status, end date and days left', async () => {
    vi.mocked(platformApi.businesses).mockResolvedValue({ data: { data: [row] } } as never)
    renderPage()
    expect(await screen.findByRole('link', { name: 'Hair & Beauty Intelligence' })).toHaveAttribute('href', '/platform/businesses/1')
    expect(screen.getByText('beauty')).toBeInTheDocument()
    expect(screen.getByText('SmartOne Company')).toBeInTheDocument()
    expect(screen.getByText('Professional')).toBeInTheDocument()
    expect(screen.getByText('Active', { selector: 'span' })).toBeInTheDocument()
    expect(screen.getByText('2027-11-25')).toBeInTheDocument()
    expect(screen.getByText('362')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /new business/i })).toHaveAttribute('href', '/platform/businesses/new')
  })

  it('filters by status and expiring in 30 days', async () => {
    vi.mocked(platformApi.businesses).mockResolvedValue({ data: { data: [row] } } as never)
    renderPage()
    await screen.findByText('SmartOne Company')
    const user = userEvent.setup()
    await user.selectOptions(screen.getByLabelText('Status'), 'grace')
    await vi.waitFor(() => expect(platformApi.businesses).toHaveBeenLastCalledWith({ status: 'grace' }))
    await user.click(screen.getByLabelText('Expiring in 30 days'))
    await vi.waitFor(() => expect(platformApi.businesses).toHaveBeenLastCalledWith({ status: 'grace', expiring_within: 30 }))
  })

  it('shows an error instead of an empty list when loading fails', async () => {
    vi.mocked(platformApi.businesses).mockRejectedValue(new Error('Network Error'))
    renderPage()
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not load businesses.')
    expect(screen.queryByText('No businesses found.')).not.toBeInTheDocument()
  })

  it('shows a Type column and filters by type', async () => {
    vi.mocked(platformApi.businesses).mockResolvedValue({ data: { data: [row, { ...row, id: 2, name: 'Fleet One', business_type: 'vehicle' }] } } as never)
    renderPage()
    await screen.findByText('Fleet One')
    expect(screen.getByRole('columnheader', { name: 'Type' })).toBeInTheDocument()
    expect(screen.getByText('Vehicle', { selector: 'td' })).toBeInTheDocument()
    expect(screen.getByText('Retail', { selector: 'td' })).toBeInTheDocument()
    await userEvent.setup().selectOptions(screen.getByLabelText('Type'), 'vehicle')
    await vi.waitFor(() => expect(platformApi.businesses).toHaveBeenLastCalledWith({ type: 'vehicle' }))
  })

  it('labels a retail business with the wholesale tier as Wholesale & Retail', async () => {
    vi.mocked(platformApi.businesses).mockResolvedValue({ data: { data: [{ ...row, id: 3, name: 'Wholesaler', wholesale: true }] } } as never)
    renderPage()
    await screen.findByText('Wholesaler')
    expect(screen.getByText('Wholesale & Retail', { selector: 'td' })).toBeInTheDocument()
  })
})
