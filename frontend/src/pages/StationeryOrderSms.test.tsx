import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { ordersApi, type CustomerOrder } from '@/api/orders'
import { businessApi } from '@/api/business'
import { makeEntitlements, signIn } from '@/test/entitlements'
import OrdersPage from './OrdersPage'
import OrderSmsCard from './settings/OrderSmsCard'

vi.setConfig({ testTimeout: 15_000 })

vi.mock('@/api/orders', async (orig) => ({
  ...(await orig<typeof import('@/api/orders')>()),
  ordersApi: { list: vi.fn(), show: vi.fn(), remind: vi.fn(), report: vi.fn(), step: vi.fn(), pay: vi.fn(), cancel: vi.fn(), voidPayment: vi.fn(), create: vi.fn(), update: vi.fn() },
}))
vi.mock('@/api/business', async (orig) => ({ ...(await orig<typeof import('@/api/business')>()), businessApi: { updateSettings: vi.fn() } }))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 1, code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 1 }] } })) },
}))
vi.mock('@/api/users', () => ({ usersApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))

const owing: CustomerOrder = {
  id: 12, status: 'delivered', client_id: 5, client_name: 'Mwanza Secondary', client_phone: '0754111222', location_id: 4, location_name: 'Shop',
  due_date: '2026-12-20', overdue: true, assigned_user_id: null, assigned_name: null, notes: null,
  total: '5000.00', paid: '2000.00', balance: '3000.00', sale_id: 30, created_at: null, cancel_reason: null,
  ready_sms_at: null, ready_sms_error: 'The customer has no valid phone number.',
  lines: [], payments: [],
  sms: [{ kind: 'debt_reminder', status: 'sent', automatic: true, sent_at: '2026-12-20T09:00:00+03:00', error: null }],
}

function wrap(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(ordersApi.list).mockResolvedValue({ data: { data: [owing] } } as never)
  vi.mocked(ordersApi.show).mockResolvedValue({ data: { data: owing } } as never)
  vi.mocked(ordersApi.remind).mockResolvedValue({ data: { data: owing } } as never)
  vi.mocked(businessApi.updateSettings).mockResolvedValue({ data: {} } as never)
})

describe('Order SMS on an order', () => {
  it('shows why the ready SMS was not sent, the SMS history, and lets the owner send a reminder', async () => {
    signIn('admin', makeEntitlements({ modules: ['customers'] }), { business_type: 'stationery' })
    wrap(<OrdersPage />)
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Open order 12' }))
    const panel = await screen.findByRole('dialog', { name: 'Order 12' })
    expect(await within(panel).findByText('Ready SMS not sent: The customer has no valid phone number.')).toBeInTheDocument()
    expect(within(panel).getByRole('list', { name: 'SMS' })).toHaveTextContent('Debt reminder (automatic) · sent')
    await user.click(within(panel).getByRole('button', { name: 'Send debt reminder SMS' }))
    await waitFor(() => expect(ordersApi.remind).toHaveBeenCalledWith(12))
  })

  it('has no reminder button for a seller', async () => {
    signIn('seller', makeEntitlements({ modules: ['customers'] }), { location_id: 4, business_type: 'stationery', permissions: ['orders.manage'] })
    wrap(<OrdersPage />)
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Open order 12' }))
    const panel = await screen.findByRole('dialog', { name: 'Order 12' })
    await within(panel).findByText(/Ready SMS not sent/)
    expect(within(panel).queryByRole('button', { name: 'Send debt reminder SMS' })).toBeNull()
  })

  it('reminds a customer from the debt report, for each order they owe on', async () => {
    vi.mocked(ordersApi.report).mockResolvedValue({ data: { data: {
      period: { from: '2026-12-01', to: '2026-12-24' }, by_status: [], payments: [], payments_total: '0.00',
      debt: [{ client_id: 5, order_ids: [12, 14], client_name: 'Mwanza Secondary', phone: '0754111222', orders: 2, balance: '8000.00', overdue: '3000.00' }],
      debt_total: '8000.00',
    } } } as never)
    signIn('admin', makeEntitlements({ modules: ['customers'] }), { business_type: 'stationery' })
    wrap(<OrdersPage />)
    const user = userEvent.setup()
    await user.click(screen.getByRole('tab', { name: 'Report' }))
    await user.click(await screen.findByRole('button', { name: 'Remind Mwanza Secondary' }))
    await waitFor(() => expect(ordersApi.remind).toHaveBeenCalledTimes(2))
    expect(ordersApi.remind).toHaveBeenCalledWith(14)
    expect(await screen.findByText('2 reminder(s) sent')).toBeInTheDocument()
  })
})

describe('Customer order SMS settings', () => {
  it('turns the ready SMS and the automatic reminders on and off', async () => {
    signIn('admin', makeEntitlements({ modules: ['customers'] }), { business_type: 'stationery' })
    wrap(<OrderSmsCard />)
    const user = userEvent.setup()
    const ready = screen.getByLabelText('Text the customer when an order is ready')
    expect(ready).toBeChecked()
    await user.click(ready)
    await waitFor(() => expect(businessApi.updateSettings).toHaveBeenCalledWith({ order_ready_sms: false }))
    await user.click(screen.getByLabelText('Send automatic debt reminders'))
    await waitFor(() => expect(businessApi.updateSettings).toHaveBeenCalledWith({ debt_reminder_sms: false }))
  })
})
