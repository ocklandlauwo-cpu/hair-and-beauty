import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import { toast } from 'sonner'
import { platformApi } from '@/api/platform'
import NewBusinessPage from './NewBusinessPage'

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
})
