import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { platformApi } from '@/api/platform'
import BusinessesPage from './BusinessesPage'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))

vi.mock('@/api/platform', async (orig) => ({
  ...(await orig<typeof import('@/api/platform')>()),
  platformApi: { businesses: vi.fn(), business: vi.fn(), updateBusiness: vi.fn(), setBusinessActive: vi.fn(), setBusinessPlan: vi.fn(), plans: vi.fn() },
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

  describe('Edit business', () => {
    const detail = { ...row, email: 'owner@salon.test', address: 'Mbagala', tin: '123', users: [], locations: [], entries: [], modules: [], limits: {}, sms: {}, trial_ends_at: null }
    const open = async () => {
      vi.mocked(platformApi.businesses).mockResolvedValue({ data: { data: [row] } } as never)
      vi.mocked(platformApi.business).mockResolvedValue({ data: { data: detail } } as never)
      vi.mocked(platformApi.plans).mockResolvedValue({ data: { data: [
        { id: 3, code: 'professional', name: 'Professional', monthly_price: '75000.00', is_active: true, business_type: 'retail' },
        { id: 2, code: 'business', name: 'Business', monthly_price: '40000.00', is_active: true, business_type: 'retail' },
        { id: 9, code: 'veh_starter', name: 'Fleet Starter', monthly_price: '10000.00', is_active: true, business_type: 'vehicle' },
        { id: 5, code: 'old', name: 'Old Retail', monthly_price: '1.00', is_active: false, business_type: 'retail' },
      ] } } as never)
      renderPage()
      await userEvent.click(await screen.findByRole('button', { name: 'Edit Hair & Beauty Intelligence' }))
      return screen.findByLabelText('Business name')
    }

    it('loads the current details and saves only the details when the status is unchanged', async () => {
      vi.mocked(platformApi.updateBusiness).mockResolvedValue({ data: { data: row } } as never)
      const name = await open()
      expect(name).toHaveValue('Hair & Beauty Intelligence')
      expect(screen.getByLabelText('Email (optional)')).toHaveValue('owner@salon.test')
      expect(screen.getByLabelText('Active')).toBeChecked()
      expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled()

      await userEvent.clear(screen.getByLabelText('Address (optional)'))
      await userEvent.type(screen.getByLabelText('Address (optional)'), 'Goba')
      await userEvent.click(screen.getByRole('button', { name: 'Save' }))
      await waitFor(() => expect(platformApi.updateBusiness).toHaveBeenCalledWith(1, expect.objectContaining({ address: 'Goba', contact_email: 'owner@salon.test' })))
      expect(platformApi.setBusinessActive).not.toHaveBeenCalled()
    })

    it('deactivates with a warning, without resending unchanged details', async () => {
      vi.mocked(platformApi.setBusinessActive).mockResolvedValue({ data: { data: row } } as never)
      await open()
      await userEvent.click(screen.getByLabelText('Inactive'))
      expect(screen.getByRole('note')).toHaveTextContent('Everyone at Hair & Beauty Intelligence is signed out')
      await userEvent.click(screen.getByRole('button', { name: 'Save and deactivate' }))
      await waitFor(() => expect(platformApi.setBusinessActive).toHaveBeenCalledWith(1, false))
      expect(platformApi.updateBusiness).not.toHaveBeenCalled()
    })

    it('does not change the status when the details are refused', async () => {
      vi.mocked(platformApi.updateBusiness).mockRejectedValue(Object.assign(new Error('x'), {
        isAxiosError: true, response: { status: 422, data: { message: 'The name field is required.' } },
      }))
      await open()
      await userEvent.type(screen.getByLabelText('TIN (optional)'), '9')
      await userEvent.click(screen.getByLabelText('Inactive'))
      await userEvent.click(screen.getByRole('button', { name: 'Save and deactivate' }))
      expect(await screen.findByRole('alert')).toBeInTheDocument()
      expect(platformApi.setBusinessActive).not.toHaveBeenCalled()
    })

    it('changes the plan to another plan of the same type, with a note', async () => {
      vi.mocked(platformApi.setBusinessPlan).mockResolvedValue({ data: { data: row } } as never)
      await open()
      const plan = screen.getByLabelText('Plan')
      await waitFor(() => expect(screen.getByRole('option', { name: /^Business — TZS 40,000\/month/ })).toBeInTheDocument())
      expect(plan).toHaveValue('3')
      expect(screen.queryByRole('option', { name: /Fleet Starter/ })).toBeNull()
      expect(screen.queryByRole('option', { name: /Old Retail/ })).toBeNull()

      await userEvent.selectOptions(plan, '2')
      expect(screen.getByRole('note')).toHaveTextContent("The new plan's limits and features apply at once")
      await userEvent.click(screen.getByRole('button', { name: 'Save' }))
      await waitFor(() => expect(platformApi.setBusinessPlan).toHaveBeenCalledWith(1, 2))
      expect(platformApi.updateBusiness).not.toHaveBeenCalled()
      expect(platformApi.setBusinessActive).not.toHaveBeenCalled()
    })
  })
})
