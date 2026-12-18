import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import { toast } from 'sonner'
import { platformApi } from '@/api/platform'
import NewBusinessPage from './NewBusinessPage'

// Every test here types through the long wizard form with userEvent (≈1.5 s alone); under a full
// parallel run that can pass the default 5 s, so the whole file gets 15 s.
vi.setConfig({ testTimeout: 15_000 })

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn() } }))

vi.mock('@/api/platform', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/platform')>()
  return {
    ...actual,
    platformApi: {
      plans: vi.fn(),
      createBusiness: vi.fn(),
    },
  }
})

const plans = [
  { id: 1, code: 'starter', name: 'Starter', monthly_price: '25000.00', annual_price: '287500.00', max_shops: 1, max_users: 3, max_products: 2000, sms_per_month: 0, features: [], is_active: true },
  { id: 2, code: 'business', name: 'Business', monthly_price: '40000.00', annual_price: '460000.00', max_shops: 3, max_users: 10, max_products: 10000, sms_per_month: 40, features: [], is_active: true },
  { id: 21, code: 'stat_starter', name: 'Starter', monthly_price: '25000.00', annual_price: '287500.00', max_shops: 1, max_users: 3, max_products: 2000, sms_per_month: 0, features: [], is_active: true, business_type: 'stationery' },
  { id: 9, code: 'veh_starter', name: 'Fleet Starter', monthly_price: '10000.00', annual_price: '100000.00', max_shops: 0, max_users: 3, max_products: null, sms_per_month: 150, features: [], is_active: true, business_type: 'vehicle', max_vehicles: 5 },
]

function setup() {
  const router = createMemoryRouter(
    [
      { path: '/platform/businesses/new', element: <NewBusinessPage /> },
      { path: '/platform/businesses/:id', element: <div>detail page</div> },
    ],
    { initialEntries: ['/platform/businesses/new'] },
  )
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={qc}><RouterProvider router={router} /></QueryClientProvider>)
}

async function fillRequired(user: ReturnType<typeof userEvent.setup>) {
  await user.type(screen.getByLabelText('Business name'), 'Salon One')
  await user.type(screen.getByLabelText('Industry'), 'beauty')
  await user.type(screen.getByLabelText('Phone'), '0712000000')
  await user.type(screen.getByLabelText('Owner name'), 'Asha Owner')
  await user.type(screen.getByLabelText('Admin name'), 'Jane Admin')
  await user.type(screen.getByLabelText('Admin email'), 'jane@salon.test')
  await user.type(screen.getByLabelText('Password'), 'secret123')
  await user.type(screen.getByLabelText('Shop 1 name'), 'Kariakoo')
}

describe('NewBusinessPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(platformApi.plans).mockResolvedValue({ data: { data: plans } } as never)
    vi.mocked(platformApi.createBusiness).mockResolvedValue({ data: { data: { id: 42 } } } as never)
  })

  it('requires the owner name and a shop name', async () => {
    setup()
    const user = userEvent.setup()
    await screen.findByRole('option', { name: /Starter/ })
    await user.click(screen.getByRole('button', { name: 'Create business' }))
    expect(await screen.findByText('Owner name is required')).toBeInTheDocument()
    expect(screen.getByText('Shop name is required')).toBeInTheDocument()
    expect(platformApi.createBusiness).not.toHaveBeenCalled()
  })

  it('always keeps at least one shop', async () => {
    setup()
    expect(screen.getByRole('button', { name: 'Remove shop 1' })).toBeDisabled()
    await userEvent.click(screen.getByRole('button', { name: 'Add shop' }))
    expect(screen.getByLabelText('Shop 2 name')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Remove shop 2' }))
    expect(screen.queryByLabelText('Shop 2 name')).not.toBeInTheDocument()
  })

  it('submits the trial payload shape', async () => {
    setup()
    const user = userEvent.setup()
    await screen.findByRole('option', { name: /Starter/ })
    await fillRequired(user)
    await user.selectOptions(screen.getByLabelText('Plan'), '2')
    await user.click(screen.getByRole('button', { name: 'Add shop' }))
    await user.type(screen.getByLabelText('Shop 2 name'), 'Mwenge')
    await user.click(screen.getByRole('button', { name: 'Create business' }))

    expect(await screen.findByText('detail page')).toBeInTheDocument()
    expect(platformApi.createBusiness).toHaveBeenCalledWith({
      business_type: 'retail',
      name: 'Salon One',
      industry: 'beauty',
      contact_phone: '0712000000',
      owner_name: 'Asha Owner',
      contact_email: null,
      address: null,
      tin: null,
      plan_id: 2,
      start: 'trial',
      admin: { name: 'Jane Admin', email: 'jane@salon.test', phone: null, password: 'secret123' },
      store_name: 'Main Store',
      shops: ['Kariakoo', 'Mwenge'],
      wholesale: false,
    })
  })

  it('toasts the over-limit warning from the create response', async () => {
    vi.mocked(platformApi.createBusiness).mockResolvedValue({ data: { data: { id: 42 }, warning: 'Over plan limit: 2/1 shops' } } as never)
    setup()
    const user = userEvent.setup()
    await screen.findByRole('option', { name: /Starter/ })
    await fillRequired(user)
    await user.click(screen.getByRole('button', { name: 'Create business' }))
    await screen.findByText('detail page')
    expect(toast.warning).toHaveBeenCalledWith('Over plan limit: 2/1 shops')
  })

  it('records a first payment with the amount pre-filled from the plan and cycle', async () => {
    setup()
    const user = userEvent.setup()
    await screen.findByRole('option', { name: /Starter/ })
    await fillRequired(user)
    await user.click(screen.getByLabelText('Record first payment'))
    expect(screen.getByLabelText('Amount (TZS)')).toHaveValue(25000)
    await user.selectOptions(screen.getByLabelText('Billing cycle'), 'annual')
    expect(screen.getByLabelText('Amount (TZS)')).toHaveValue(287500)
    await user.selectOptions(screen.getByLabelText('Payment method'), 'mpesa')
    await user.type(screen.getByLabelText('Reference (optional)'), 'MP123')
    await user.clear(screen.getByLabelText('Paid on'))
    await user.type(screen.getByLabelText('Paid on'), '2026-11-28')
    await user.click(screen.getByRole('button', { name: 'Create business' }))

    await screen.findByText('detail page')
    const payload = vi.mocked(platformApi.createBusiness).mock.calls[0][0]
    expect(payload.start).toBe('payment')
    expect(payload.plan_id).toBe(1)
    expect(payload.payment).toEqual({
      billing_cycle: 'annual',
      period_start: null,
      amount: 287500,
      payment_method: 'mpesa',
      payment_reference: 'MP123',
      paid_at: '2026-11-28',
    })
  })

  it('defaults to Retail and lists only retail plans', async () => {
    setup()
    await screen.findByRole('option', { name: /Starter/ })
    expect(screen.getByLabelText('Retail')).toBeChecked()
    expect(screen.queryByRole('option', { name: /Fleet Starter/ })).not.toBeInTheDocument()
    expect(screen.getByLabelText('Central store name')).toBeInTheDocument()
  })

  it('switching to Vehicle clears the plan, lists vehicle plans and hides store and shops', async () => {
    setup()
    const user = userEvent.setup()
    await screen.findByRole('option', { name: /Starter/ })
    await user.click(screen.getByLabelText('Vehicle'))
    expect(await screen.findByRole('option', { name: /Fleet Starter/ })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: 'Starter' })).not.toBeInTheDocument()
    expect(screen.getByLabelText('Plan')).toHaveValue('9')
    expect(screen.queryByLabelText('Central store name')).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Shop 1 name')).not.toBeInTheDocument()
    await user.click(screen.getByLabelText('Retail'))
    expect(screen.getByLabelText('Plan')).toHaveValue('1')
  })

  it('Wholesale & Retail posts a retail business with wholesale on, on a retail plan', async () => {
    setup()
    const user = userEvent.setup()
    await screen.findByRole('option', { name: /Starter/ })
    await user.click(screen.getByLabelText('Wholesale & Retail'))
    expect(screen.getByLabelText('Wholesale & Retail')).toBeChecked()
    expect(screen.getByLabelText('Retail')).not.toBeChecked()
    expect(screen.getByText(/wholesale price and a wholesale quantity threshold/)).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: /Fleet Starter/ })).not.toBeInTheDocument()
    expect(screen.getByLabelText('Central store name')).toBeInTheDocument()
    await fillRequired(user)
    await user.click(screen.getByRole('button', { name: 'Create business' }))
    expect(await screen.findByText('detail page')).toBeInTheDocument()
    const payload = vi.mocked(platformApi.createBusiness).mock.calls[0][0]
    expect(payload.business_type).toBe('retail')
    expect(payload.wholesale).toBe(true)
    expect(payload.shops).toEqual(['Kariakoo'])
  })

  it('posts business_type vehicle without store_name or shops', async () => {
    setup()
    const user = userEvent.setup()
    await screen.findByRole('option', { name: /Starter/ })
    await user.click(screen.getByLabelText('Vehicle'))
    await screen.findByRole('option', { name: /Fleet Starter/ })
    await user.type(screen.getByLabelText('Business name'), 'Fleet One')
    await user.type(screen.getByLabelText('Industry'), 'transport')
    await user.type(screen.getByLabelText('Phone'), '0712000000')
    await user.type(screen.getByLabelText('Owner name'), 'Asha Owner')
    await user.type(screen.getByLabelText('Admin name'), 'Jane Admin')
    await user.type(screen.getByLabelText('Admin email'), 'jane@fleet.test')
    await user.type(screen.getByLabelText('Password'), 'secret123')
    await user.click(screen.getByRole('button', { name: 'Create business' }))
    expect(await screen.findByText('detail page')).toBeInTheDocument()
    const payload = vi.mocked(platformApi.createBusiness).mock.calls[0][0]
    expect(payload.business_type).toBe('vehicle')
    expect(payload.plan_id).toBe(9)
    expect(payload).not.toHaveProperty('shops')
    expect(payload).not.toHaveProperty('store_name')
  })

  it('creates a stationery business with a store and shops on a stationery plan', async () => {
    setup()
    const user = userEvent.setup()
    await screen.findByRole('option', { name: /Starter/ })
    await user.click(screen.getByLabelText('Stationery'))
    await waitFor(() => expect(screen.getByLabelText('Plan')).toHaveValue('21'))
    expect(screen.getByLabelText('Central store name')).toBeInTheDocument()
    await fillRequired(user)
    await user.click(screen.getByRole('button', { name: 'Create business' }))
    expect(await screen.findByText('detail page')).toBeInTheDocument()
    const payload = vi.mocked(platformApi.createBusiness).mock.calls[0][0]
    expect(payload).toMatchObject({ business_type: 'stationery', plan_id: 21, single_shop: false, store_name: 'Main Store', shops: ['Kariakoo'] })
  })

  it('creates a single-shop stationery business without a store or a second shop', async () => {
    setup()
    const user = userEvent.setup()
    await screen.findByRole('option', { name: /Starter/ })
    await user.click(screen.getByLabelText('Stationery'))
    await user.click(screen.getByLabelText(/Single shop/))
    expect(screen.queryByLabelText('Central store name')).toBeNull()
    expect(screen.queryByRole('button', { name: 'Add shop' })).toBeNull()
    await fillRequired(user)
    await user.click(screen.getByRole('button', { name: 'Create business' }))
    expect(await screen.findByText('detail page')).toBeInTheDocument()
    const payload = vi.mocked(platformApi.createBusiness).mock.calls[0][0]
    expect(payload).toMatchObject({ business_type: 'stationery', single_shop: true, shops: ['Kariakoo'] })
    expect(payload).not.toHaveProperty('store_name')
  })
})
