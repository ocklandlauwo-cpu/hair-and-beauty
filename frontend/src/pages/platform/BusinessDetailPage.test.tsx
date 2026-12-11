import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import { AuthProvider } from '@/contexts/AuthContext'
import { toast } from 'sonner'
import { platformApi } from '@/api/platform'
import BusinessDetailPage from './BusinessDetailPage'

vi.mock('@/api/auth', () => ({
  authApi: {
    publicBusiness: vi.fn(() => Promise.resolve({ data: { data: { name: 'Salon One', logo_url: null } } })),
    login: vi.fn(), me: vi.fn(), logoutAs: vi.fn(), endImpersonationAs: vi.fn(),
  },
}))
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn() } }))

vi.mock('@/api/platform', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/platform')>()
  return {
    ...actual,
    platformApi: {
      business: vi.fn(),
      plans: vi.fn(),
      updateBusiness: vi.fn(),
      setBusinessActive: vi.fn(),
      createLocation: vi.fn(),
      setModules: vi.fn(),
      updateLocation: vi.fn(),
      createEntry: vi.fn(),
      voidEntry: vi.fn(),
      impersonate: vi.fn(),
      uploadBusinessLogo: vi.fn(),
      removeBusinessLogo: vi.fn(),
    },
  }
})

const entry = {
  plan_id: null, billing_cycle: null, addon_type: null, addon_quantity: null, period_start: null, period_end: null,
  payment_method: null, payment_reference: null, paid_at: null, note: null, created_by: 1, created_at: '2026-11-26T10:00:00+03:00',
  voided_at: null, voided_by: null, void_reason: null,
}

const detail = {
  id: 7, name: 'Salon One', slug: 'salon-one', industry: 'beauty', owner_name: 'Asha Owner', phone: '0712000000',
  plan: { id: 2, code: 'business', name: 'Business' }, is_active: true, users_count: 2,
  access: { status: 'active', ends_at: '2027-11-25', grace_ends_at: '2027-12-02', days_left: 362 },
  email: null, address: null, tin: null, trial_ends_at: null,
  modules: ['customers', 'attendance'],
  limits: { shops: { max: 3, used: 2 }, users: { max: 10, used: 2 }, products: { max: null, used: 41 } },
  users: [
    { id: 4, name: 'Abel Limited', email: 'abel@salon.test', phone: null, role: 'admin', is_active: true, can_impersonate: false },
    { id: 5, name: 'Jane Admin', email: 'jane@salon.test', phone: null, role: 'admin', is_active: true, can_impersonate: true },
    { id: 6, name: 'Sam Seller', email: 'sam@salon.test', phone: null, role: 'seller', is_active: true, can_impersonate: false },
  ],
  locations: [
    { id: 11, name: 'Main Store', type: 'store', is_active: true },
    { id: 12, name: 'Kariakoo', type: 'shop', is_active: true },
  ],
  entries: [
    { ...entry, id: 101, type: 'subscription', plan_id: 2, billing_cycle: 'annual', period_start: '2026-11-26', period_end: '2027-11-25',
      amount: '460000.00', payment_method: 'mpesa', paid_at: '2026-11-26', note: 'First year' },
    { ...entry, id: 102, type: 'addon', addon_type: 'sms', addon_quantity: 100, amount: '5000.00', payment_method: 'cash', paid_at: '2026-11-27',
      voided_at: '2026-11-27T12:00:00+03:00', voided_by: 1, void_reason: 'Typo' },
  ],
}

const plans = [
  { id: 1, code: 'starter', name: 'Starter', monthly_price: '25000.00', annual_price: '287500.00', max_shops: 1, max_users: 3, max_products: 2000, sms_per_month: 0, features: [], is_active: true },
  { id: 2, code: 'business', name: 'Business', monthly_price: '40000.00', annual_price: '460000.00', max_shops: 3, max_users: 10, max_products: 10000, sms_per_month: 40, features: [], is_active: true },
]

function setup() {
  const router = createMemoryRouter(
    [
      { path: '/platform/businesses/:id', element: <BusinessDetailPage /> },
      { path: '/', element: <div>business home</div> },
    ],
    { initialEntries: ['/platform/businesses/7'] },
  )
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={qc}>
      <AuthProvider>
        <RouterProvider router={router} />
      </AuthProvider>
    </QueryClientProvider>,
  )
}

describe('BusinessDetailPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
    vi.mocked(platformApi.business).mockResolvedValue({ data: { data: detail } } as never)
    vi.mocked(platformApi.plans).mockResolvedValue({ data: { data: plans } } as never)
    vi.mocked(platformApi.createEntry).mockResolvedValue({ data: { data: {} } } as never)
    vi.mocked(platformApi.voidEntry).mockResolvedValue({ data: { data: {} } } as never)
  })

  it('shows details, users and locations', async () => {
    setup()
    expect(await screen.findByRole('heading', { name: 'Salon One' })).toBeInTheDocument()
    expect(screen.getByText('Sam Seller')).toBeInTheDocument()
    expect(screen.getByDisplayValue('Kariakoo')).toBeInTheDocument()
    expect(screen.getByTestId('ends-at')).toHaveTextContent('2027-11-25')
  })

  it('shows the business SMS usage', async () => {
    vi.mocked(platformApi.business).mockResolvedValue({ data: { data: {
      ...detail, sms: { enabled: true, allowance: 40, allowance_used: 28, topups: [{ entry_id: 1, quantity: 100, used: 0, left: 100, period_end: '2026-12-31' }], left: 112 },
    } } } as never)
    setup()
    expect(await screen.findByText('SMS this month: 28 of 40 used · 100 top-up left')).toBeInTheDocument()
  })

  it('lists entries with voided ones struck through', async () => {
    setup()
    const voided = (await screen.findByText(/Typo/)).closest('tr')!
    expect(voided.className).toContain('line-through')
    expect(within(voided).queryByRole('button', { name: /void/i })).not.toBeInTheDocument()
    const live = screen.getByText('First year').closest('tr')!
    expect(live.className).not.toContain('line-through')
    expect(within(live).getByRole('button', { name: 'Void' })).toBeInTheDocument()
  })

  it('voids an entry with a reason', async () => {
    setup()
    const user = userEvent.setup()
    const live = (await screen.findByText('First year')).closest('tr')!
    await user.click(within(live).getByRole('button', { name: 'Void' }))
    const dialog = screen.getByRole('dialog', { name: 'Void entry' })
    await user.click(within(dialog).getByRole('button', { name: 'Void entry' }))
    expect(within(dialog).getByText('Reason is required')).toBeInTheDocument()
    await user.type(within(dialog).getByLabelText('Reason'), 'Wrong amount')
    await user.click(within(dialog).getByRole('button', { name: 'Void entry' }))
    await vi.waitFor(() => expect(platformApi.voidEntry).toHaveBeenCalledWith(101, 'Wrong amount'))
  })

  it('requires a reason to add days', async () => {
    setup()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Add days' }))
    const dialog = screen.getByRole('dialog', { name: 'Add days' })
    await user.type(within(dialog).getByLabelText('Days'), '10')
    await user.click(within(dialog).getByRole('button', { name: 'Save' }))
    expect(await within(dialog).findByText('Reason is required')).toBeInTheDocument()
    expect(platformApi.createEntry).not.toHaveBeenCalled()

    await user.type(within(dialog).getByLabelText('Reason'), 'Goodwill for outage')
    await user.click(within(dialog).getByRole('button', { name: 'Save' }))
    await vi.waitFor(() => expect(platformApi.createEntry).toHaveBeenCalledWith(7, { type: 'extension', days: 10, note: 'Goodwill for outage' }))
  })

  it('pre-fills the payment amount from the plan and cycle', async () => {
    setup()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Record payment' }))
    const dialog = screen.getByRole('dialog', { name: 'Record payment' })
    await within(dialog).findByRole('option', { name: 'Starter' })
    expect(within(dialog).getByLabelText('Plan')).toHaveValue('2')
    expect(within(dialog).getByLabelText('Amount (TZS)')).toHaveValue(40000)
    await user.selectOptions(within(dialog).getByLabelText('Billing cycle'), 'annual')
    expect(within(dialog).getByLabelText('Amount (TZS)')).toHaveValue(460000)
    await user.selectOptions(within(dialog).getByLabelText('Payment method'), 'bank')
    await user.click(within(dialog).getByRole('button', { name: 'Save' }))
    await vi.waitFor(() => expect(platformApi.createEntry).toHaveBeenCalled())
    expect(vi.mocked(platformApi.createEntry).mock.calls[0][1]).toMatchObject({
      type: 'subscription', plan_id: 2, billing_cycle: 'annual', amount: 460000, payment_method: 'bank',
    })
  })

  it('requires a period start when a period end is given', async () => {
    setup()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Record payment' }))
    const dialog = screen.getByRole('dialog', { name: 'Record payment' })
    await within(dialog).findByRole('option', { name: 'Starter' })
    await user.type(within(dialog).getByLabelText('Period end (optional)'), '2027-12-31')
    await user.selectOptions(within(dialog).getByLabelText('Payment method'), 'bank')
    await user.click(within(dialog).getByRole('button', { name: 'Save' }))
    expect(await within(dialog).findByText('Enter the period start too')).toBeInTheDocument()
    expect(platformApi.createEntry).not.toHaveBeenCalled()
  })

  it('adds an add-on', async () => {
    setup()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Add add-on' }))
    const dialog = screen.getByRole('dialog', { name: 'Add add-on' })
    await user.selectOptions(within(dialog).getByLabelText('Type'), 'branch')
    await user.clear(within(dialog).getByLabelText('Quantity'))
    await user.type(within(dialog).getByLabelText('Quantity'), '2')
    await user.type(within(dialog).getByLabelText('Amount (TZS)'), '20000')
    await user.selectOptions(within(dialog).getByLabelText('Payment method'), 'cash')
    await user.click(within(dialog).getByRole('button', { name: 'Save' }))
    await vi.waitFor(() => expect(platformApi.createEntry).toHaveBeenCalled())
    expect(vi.mocked(platformApi.createEntry).mock.calls[0][1]).toMatchObject({
      type: 'addon', addon_type: 'branch', addon_quantity: 2, amount: 20000, payment_method: 'cash',
    })
  })

  it('logs in as an active admin and keeps the super admin token aside', async () => {
    localStorage.setItem('auth_token', 'sa-token')
    localStorage.setItem('auth_user', JSON.stringify({ id: 9, name: 'Super', role: 'super_admin' }))
    vi.mocked(platformApi.impersonate).mockResolvedValue({ data: { data: {
      token: 'imp-token',
      user: { id: 5, name: 'Jane Admin', email: 'jane@salon.test', role: 'admin', location_id: null, is_active: true, business: { id: 7, name: 'Salon One' } },
      business: { id: 7, name: 'Salon One' },
      expires_at: '2026-11-29T12:00:00.000000Z',
    } } } as never)
    setup()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Log in as' }))
    const dialog = screen.getByRole('dialog', { name: 'Log in as' })
    // Only active admins are offered, built-in Administrators over a restricted admin-based role.
    expect(within(dialog).queryByRole('option', { name: /Sam Seller/ })).not.toBeInTheDocument()
    expect(within(dialog).queryByRole('option', { name: /Abel Limited/ })).not.toBeInTheDocument()
    expect(within(dialog).getByRole('combobox')).toHaveValue('5')
    await user.click(within(dialog).getByRole('button', { name: 'Log in' }))

    expect(await screen.findByText('business home')).toBeInTheDocument()
    expect(platformApi.impersonate).toHaveBeenCalledWith(7, 5)
    expect(localStorage.getItem('auth_token')).toBe('imp-token')
    expect(localStorage.getItem('platform_auth_token')).toBe('sa-token')
  })

  it('asks for confirmation before deactivating', async () => {
    vi.mocked(platformApi.setBusinessActive).mockResolvedValue({ data: { data: {} } } as never)
    setup()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Deactivate' }))
    expect(platformApi.setBusinessActive).not.toHaveBeenCalled()
    const dialog = screen.getByRole('dialog', { name: 'Deactivate business' })
    await user.click(within(dialog).getByRole('button', { name: 'Deactivate' }))
    await vi.waitFor(() => expect(platformApi.setBusinessActive).toHaveBeenCalledWith(7, false))
  })

  it('shows usage against plan limits', async () => {
    setup()
    expect(await screen.findByText('Shops 2 of 3')).toBeInTheDocument()
    expect(screen.getByText('Users 2 of 10')).toBeInTheDocument()
    expect(screen.getByText('Products 41 of unlimited')).toBeInTheDocument()
  })

  it('saves the ticked modules', async () => {
    vi.mocked(platformApi.setModules).mockResolvedValue({ data: { data: { id: 7, modules: [] } } } as never)
    setup()
    const user = userEvent.setup()
    expect(await screen.findByLabelText('Customers')).toBeChecked()
    expect(screen.getByLabelText('Saloon Center')).not.toBeChecked()
    await user.click(screen.getByLabelText('Customers'))
    await user.click(screen.getByLabelText('Wholesale price tier'))
    await user.click(screen.getByRole('button', { name: 'Save modules' }))
    await vi.waitFor(() => expect(platformApi.setModules).toHaveBeenCalledWith(7, ['attendance', 'wholesale_tier']))
  })

  it('toasts the over-limit warning after adding a location', async () => {
    vi.mocked(platformApi.createLocation).mockResolvedValue({ data: { data: {}, warning: 'Over plan limit: 4/3 shops' } } as never)
    setup()
    const user = userEvent.setup()
    await user.type(await screen.findByLabelText('New location name'), 'Mwenge')
    await user.click(screen.getByRole('button', { name: 'Add' }))
    await vi.waitFor(() => expect(toast.warning).toHaveBeenCalledWith('Over plan limit: 4/3 shops'))
  })

  it('saves an empty module selection', async () => {
    vi.mocked(platformApi.setModules).mockResolvedValue({ data: { data: { id: 7, modules: [] } } } as never)
    setup()
    const user = userEvent.setup()
    await user.click(await screen.findByLabelText('Customers'))
    await user.click(screen.getByLabelText('Attendance'))
    await user.click(screen.getByRole('button', { name: 'Save modules' }))
    await vi.waitFor(() => expect(platformApi.setModules).toHaveBeenCalledWith(7, []))
  })

  it('toasts the warning when reactivating a shop beyond the limit', async () => {
    vi.mocked(platformApi.updateLocation).mockResolvedValue({ data: { data: {}, warning: 'Over plan limit: 4/3 shops' } } as never)
    setup()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Switch off Kariakoo' }))
    await vi.waitFor(() => expect(toast.warning).toHaveBeenCalledWith('Over plan limit: 4/3 shops'))
  })

  it('shows the business login link and copies it', async () => {
    setup()
    const link = await screen.findByTestId('login-link')
    expect(link).toHaveTextContent(`${window.location.origin}/biashara-kidigit/salon-one`)
    const user = userEvent.setup()
    // After setup(): user-event installs its own clipboard stub.
    const writeText = vi.fn(() => Promise.resolve())
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    await user.click(screen.getByRole('button', { name: /Copy/ }))
    await vi.waitFor(() => expect(writeText).toHaveBeenCalledWith(`${window.location.origin}/biashara-kidigit/salon-one`))
    expect(toast.success).toHaveBeenCalledWith('Login link copied.')
  })

  it('uploads the business logo through the platform route', async () => {
    vi.mocked(platformApi.uploadBusinessLogo).mockResolvedValue({ data: { data: { name: 'Salon One', display_name: null, logo_url: 'http://x/storage/logos/7-a.png' } } } as never)
    setup()
    await screen.findByTestId('login-link')
    expect(screen.getByText('No logo')).toBeInTheDocument()
    // The refreshed detail carries the new logo_url.
    vi.mocked(platformApi.business).mockResolvedValue({ data: { data: { ...detail, logo_url: 'http://x/storage/logos/7-a.png' } } } as never)
    const file = new File(['png'], 'logo.png', { type: 'image/png' })
    await userEvent.setup().upload(screen.getByLabelText('Logo file'), file)
    expect(platformApi.uploadBusinessLogo).toHaveBeenCalledWith(7, file)
    expect(await screen.findByRole('img', { name: 'Business logo' })).toHaveAttribute('src', 'http://x/storage/logos/7-a.png')
  })

  it('shows a vehicle business with Vehicles usage and no Modules or Shops sections', async () => {
    vi.mocked(platformApi.business).mockResolvedValue({ data: { data: {
      ...detail, business_type: 'vehicle', modules: [], locations: [],
      limits: { vehicles: { max: 5, used: 3 }, users: { max: 3, used: 2 } },
    } } } as never)
    setup()
    expect(await screen.findByRole('heading', { name: 'Salon One' })).toBeInTheDocument()
    expect(screen.getByText('Vehicles 3 / 5')).toBeInTheDocument()
    expect(screen.getByText('Users 2 / 3')).toBeInTheDocument()
    expect(screen.getByText('Vehicle', { selector: 'dd' })).toBeInTheDocument()
    expect(screen.queryByRole('heading', { name: 'Modules' })).not.toBeInTheDocument()
    expect(screen.queryByRole('heading', { name: /shops|locations/i })).not.toBeInTheDocument()
  })

  it('shows the business type read-only for a retail business', async () => {
    setup()
    await screen.findByRole('heading', { name: 'Salon One' })
    expect(screen.getByText('Retail', { selector: 'dd' })).toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Modules' })).toBeInTheDocument()
  })

  const vehiclePlan = { ...plans[0], id: 9, code: 'veh_starter', name: 'Fleet Starter', business_type: 'vehicle', max_vehicles: 5 }

  it('offers only retail plans when recording a payment for a retail business', async () => {
    vi.mocked(platformApi.plans).mockResolvedValue({ data: { data: [...plans, vehiclePlan] } } as never)
    setup()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Record payment' }))
    const dialog = screen.getByRole('dialog', { name: 'Record payment' })
    await within(dialog).findByRole('option', { name: 'Starter' })
    expect(within(dialog).queryByRole('option', { name: 'Fleet Starter' })).not.toBeInTheDocument()
  })

  it('offers only vehicle plans for a vehicle business, and no extra-shop add-on', async () => {
    vi.mocked(platformApi.business).mockResolvedValue({ data: { data: {
      ...detail, business_type: 'vehicle', plan: { id: 9, code: 'veh_starter', name: 'Fleet Starter' }, modules: [], locations: [],
      limits: { vehicles: { max: 5, used: 3 }, users: { max: 3, used: 2 } },
    } } } as never)
    vi.mocked(platformApi.plans).mockResolvedValue({ data: { data: [...plans, vehiclePlan] } } as never)
    setup()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Record payment' }))
    const pay = screen.getByRole('dialog', { name: 'Record payment' })
    await within(pay).findByRole('option', { name: 'Fleet Starter' })
    expect(within(pay).queryByRole('option', { name: 'Starter' })).not.toBeInTheDocument()
    expect(within(pay).queryByRole('option', { name: 'Business' })).not.toBeInTheDocument()
    await user.click(within(pay).getByRole('button', { name: 'Cancel' }))

    await user.click(screen.getByRole('button', { name: 'Add add-on' }))
    const addon = screen.getByRole('dialog', { name: 'Add add-on' })
    expect(within(addon).queryByRole('option', { name: 'Extra shop' })).not.toBeInTheDocument()
    expect(within(addon).getByRole('option', { name: 'Extra user' })).toBeInTheDocument()
  })
})
