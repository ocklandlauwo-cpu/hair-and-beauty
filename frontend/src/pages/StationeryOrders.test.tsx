import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { ordersApi, type CustomerOrder } from '@/api/orders'
import { makeEntitlements, signIn } from '@/test/entitlements'
import OrdersPage from './OrdersPage'
import { StationerySection } from './DashboardPage'
import Sidebar from '@/components/layout/Sidebar'

vi.setConfig({ testTimeout: 15_000 })

vi.mock('@/api/orders', async (orig) => ({
  ...(await orig<typeof import('@/api/orders')>()),
  ordersApi: { list: vi.fn(), show: vi.fn(), create: vi.fn(), update: vi.fn(), step: vi.fn(), cancel: vi.fn(), pay: vi.fn(), voidPayment: vi.fn(), report: vi.fn() },
}))
vi.mock('@/api/clients', () => ({ clientsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 5, name: 'Mwanza Secondary', phone: '0754111222' }] } })) } }))
vi.mock('@/api/products', () => ({ productsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 9, name: 'Pen' }] } })) } }))
vi.mock('@/api/services', async (orig) => ({
  ...(await orig<typeof import('@/api/services')>()),
  servicesApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 3, name: 'Binding', price: '1500.00', charge_unit: 'document', has_per_sheet: false }] } })) },
}))
vi.mock('@/api/locations', () => ({ locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 4, name: 'Shop', type: 'shop', is_active: true }] } })) } }))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 1, code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 1 }] } })) },
}))
vi.mock('@/api/users', () => ({ usersApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))

const confirmed: CustomerOrder = {
  id: 12, status: 'confirmed', client_id: 5, client_name: 'Mwanza Secondary', client_phone: '0754111222', location_id: 4, location_name: 'Shop',
  due_date: '2026-12-24', overdue: false, assigned_user_id: null, assigned_name: null, notes: null,
  total: '35000.00', paid: '15000.00', balance: '20000.00', sale_id: null, created_at: null, cancel_reason: null,
  lines: [{ id: 1, kind: 'service', product_id: null, service_id: 3, name: 'Binding', unit: 'base', unit_label: 'document', quantity: '20.000', duplex: false, unit_price: '1500.00', line_total: '30000.00' }],
  payments: [{ id: 7, kind: 'payment', amount: '15000.00', payment_method: 'cash', paid_on: '2026-12-21', received_by_name: 'Asha', voided: false, void_reason: null }],
}

function wrap(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

const ent = () => makeEntitlements({ modules: ['customers'] })

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(ordersApi.list).mockResolvedValue({ data: { data: [confirmed] } } as never)
  vi.mocked(ordersApi.show).mockResolvedValue({ data: { data: confirmed } } as never)
  vi.mocked(ordersApi.create).mockResolvedValue({ data: { data: { ...confirmed, status: 'quotation' } } } as never)
  vi.mocked(ordersApi.step).mockResolvedValue({ data: { data: confirmed } } as never)
  vi.mocked(ordersApi.pay).mockResolvedValue({ data: { data: confirmed } } as never)
  vi.mocked(ordersApi.cancel).mockResolvedValue({ data: { data: confirmed } } as never)
})

describe('Customer orders page', () => {
  it('saves a quotation with a customer, deadline, product and service lines', async () => {
    signIn('seller', ent(), { location_id: 4, business_type: 'stationery', permissions: ['orders.manage'] })
    wrap(<OrdersPage />)
    const user = userEvent.setup()
    await user.click(screen.getByRole('button', { name: /new order/i }))
    const dialog = screen.getByRole('dialog', { name: 'New order' })
    await within(dialog).findByRole('option', { name: 'Mwanza Secondary (0754111222)' })
    await user.selectOptions(within(dialog).getByLabelText('Customer'), '5')
    await user.type(within(dialog).getByLabelText('Collection deadline'), '2026-12-24')
    await user.click(within(dialog).getByRole('button', { name: /add product/i }))
    await within(dialog).findByRole('option', { name: 'Pen' })
    await user.selectOptions(within(dialog).getByLabelText('Product'), '9')
    await user.clear(within(dialog).getByLabelText('Qty'))
    await user.type(within(dialog).getByLabelText('Qty'), '10')
    await user.click(within(dialog).getByRole('button', { name: /add service/i }))
    await within(dialog).findByRole('option', { name: /binding/i })
    await user.selectOptions(within(dialog).getByLabelText('Service'), '3')
    await user.clear(within(dialog).getAllByLabelText('Qty')[1])
    await user.type(within(dialog).getAllByLabelText('Qty')[1], '20')
    await user.click(within(dialog).getByRole('button', { name: 'Save quotation' }))
    await waitFor(() => expect(ordersApi.create).toHaveBeenCalledWith({
      client_id: 5, location_id: undefined, due_date: '2026-12-24', notes: null,
      items: [{ product_id: 9, quantity: 10, unit: 'base' }], services: [{ service_id: 3, quantity: 20, duplex: false }],
    }))
  })

  it('shows the balance, takes a payment and completes the order; a seller cannot cancel', async () => {
    signIn('seller', ent(), { location_id: 4, business_type: 'stationery', permissions: ['orders.manage'] })
    wrap(<OrdersPage />)
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Open order 12' }))
    const panel = await screen.findByRole('dialog', { name: 'Order 12' })
    expect(await within(panel).findByText('TZS 20,000')).toBeInTheDocument()
    await user.click(within(panel).getByRole('button', { name: 'Full balance' }))
    await user.click(within(panel).getByRole('button', { name: 'Record payment' }))
    await waitFor(() => expect(ordersApi.pay).toHaveBeenCalledWith(12, { amount: 20000, payment_method: 'cash' }))
    await user.click(within(panel).getByRole('button', { name: 'Complete (takes stock)' }))
    await waitFor(() => expect(ordersApi.step).toHaveBeenCalledWith(12, 'complete'))
    expect(within(panel).queryByRole('button', { name: 'Cancel order' })).toBeNull()
    expect(screen.queryByRole('tab', { name: 'Report' })).toBeNull()
  })

  it('lets the owner cancel with a reason and a refund', async () => {
    signIn('admin', ent(), { business_type: 'stationery' })
    wrap(<OrdersPage />)
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Open order 12' }))
    const panel = await screen.findByRole('dialog', { name: 'Order 12' })
    const cancel = await within(panel).findByRole('button', { name: 'Cancel order' })
    expect(cancel).toBeDisabled()
    await user.type(within(panel).getByLabelText(/^Reason/), 'Customer changed mind')
    await user.type(within(panel).getByLabelText(/^Refund/), '6000')
    await user.click(cancel)
    await waitFor(() => expect(ordersApi.cancel).toHaveBeenCalledWith(12, { reason: 'Customer changed mind', refund_amount: 6000, refund_method: 'cash' }))
    expect(screen.getByRole('tab', { name: 'Report' })).toBeInTheDocument()
  })
})

describe('Orders on the dashboard and menu', () => {
  it('shows open orders, due ones and customer debt', () => {
    render(<StationerySection data={{
      today: { products: '0', services: '0' }, this_month: { products: '0', services: '0' }, services_by_activity_month: [],
      orders: { open: 4, due: 2, debt: '45000.00' },
    }} />)
    expect(screen.getByText('Open Orders').nextSibling).toHaveTextContent('4')
    expect(screen.getByText('Customer Debt').nextSibling).toHaveTextContent('45,000')
  })

  it('shows Customer Orders only with the Customers module in a stationery business', () => {
    signIn('admin', ent(), { business_type: 'stationery' })
    const { unmount } = wrap(<Sidebar isOpen onClose={() => {}} />)
    expect(screen.getByRole('link', { name: 'Customer Orders' })).toHaveAttribute('href', '/orders')
    unmount()
    signIn('admin', makeEntitlements({ modules: [] }), { business_type: 'stationery' })
    const second = wrap(<Sidebar isOpen onClose={() => {}} />)
    expect(screen.queryByRole('link', { name: 'Customer Orders' })).toBeNull()
    second.unmount()
    signIn('admin', ent(), { business_type: 'retail' })
    wrap(<Sidebar isOpen onClose={() => {}} />)
    expect(screen.queryByRole('link', { name: 'Customer Orders' })).toBeNull()
  })
})
