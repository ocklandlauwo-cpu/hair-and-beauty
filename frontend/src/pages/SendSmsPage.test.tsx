import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { smsApi, type SmsUsage } from '@/api/sms'
import { clientsApi } from '@/api/clients'
import SendSmsPage from './SendSmsPage'

vi.mock('@/api/sms', async (orig) => ({
  ...(await orig<typeof import('@/api/sms')>()),
  smsApi: { usage: vi.fn(), messages: vi.fn(), sendToCustomers: vi.fn() },
}))
vi.mock('@/api/clients', () => ({ clientsApi: { list: vi.fn() } }))

const usage = (left: number, over: Partial<SmsUsage> = {}): SmsUsage => ({
  enabled: true, allowance: 160, allowance_used: 0, topups: [], left, ...over,
})

const client = (id: number, phone: string | null) => ({
  id, location_id: 1, location_name: 'Main', name: `Client ${id}`, phone, notes: null, is_active: true,
  last_purchase_date: null, days_since_purchase: null, last_products: null,
})

function setup(clients: ReturnType<typeof client>[], u: SmsUsage) {
  localStorage.setItem('auth_token', 't')
  localStorage.setItem('auth_user', JSON.stringify({
    id: 1, name: 'A', email: 'a@x', role: 'admin', is_active: true, location_id: null,
    created_at: '', updated_at: '',
  }))
  vi.mocked(smsApi.usage).mockResolvedValue({ data: { data: u } } as never)
  vi.mocked(clientsApi.list).mockResolvedValue({ data: { data: clients, meta: { current_page: 1, last_page: 1, per_page: 200, total: clients.length } } } as never)
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><SendSmsPage /></AuthProvider></QueryClientProvider>)
}

const many = (n: number) => Array.from({ length: n }, (_, i) => client(i + 1, '0712000000'))

describe('SendSmsPage', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('shows 2 SMS per customer for a 161 character message', async () => {
    setup(many(1), usage(160))
    await userEvent.type(await screen.findByLabelText('Message'), 'a'.repeat(161))
    expect(screen.getByText('2 SMS per customer')).toBeInTheDocument()
  }, 30000)

  it('shows the cost of the selected customers against what is left', async () => {
    setup(many(25), usage(160))
    const u = userEvent.setup()
    await u.type(await screen.findByLabelText('Message'), 'Hello')
    await u.click(await screen.findByRole('checkbox', { name: 'Select all with a phone' }))
    expect(screen.getByText('25 customers × 1 SMS = 25 of your 160 left')).toBeInTheDocument()
  })

  it('does not let customers without a phone be selected', async () => {
    setup([client(1, null), client(2, '0712000000')], usage(160))
    expect(await screen.findByRole('checkbox', { name: 'Client 1' })).toBeDisabled()
    expect(screen.getByRole('checkbox', { name: 'Client 2' })).toBeEnabled()
  })

  it('disables sending and explains when more SMS are needed than left', async () => {
    setup(many(50), usage(12))
    const u = userEvent.setup()
    await u.type(await screen.findByLabelText('Message'), 'Hello')
    await u.click(await screen.findByRole('checkbox', { name: 'Select all with a phone' }))
    expect(screen.getByText('You need 50 SMS but have 12 left.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Send SMS' })).toBeDisabled()
  })

  it('sends and shows the sent, failed and skipped counts', async () => {
    setup(many(3), usage(160))
    vi.mocked(smsApi.sendToCustomers).mockResolvedValue({
      data: { data: { sent: 1, failed: 1, skipped: 1, segments_charged: 2, message_ids: [1, 2, 3] } },
    } as never)
    const u = userEvent.setup()
    await u.type(await screen.findByLabelText('Message'), 'Hello')
    await u.click(await screen.findByRole('checkbox', { name: 'Select all with a phone' }))
    await u.click(screen.getByRole('button', { name: 'Send SMS' }))
    await vi.waitFor(() => expect(smsApi.sendToCustomers).toHaveBeenCalledWith({ message: 'Hello', client_ids: [1, 2, 3] }))
    expect(await screen.findByText('Sent 1 · Failed 1 · Skipped 1')).toBeInTheDocument()
  })

  it('shows the server message when the balance is short', async () => {
    setup(many(1), usage(160))
    vi.mocked(smsApi.sendToCustomers).mockRejectedValue({
      response: { status: 422, data: { code: 'sms_not_enough', message: 'You need 5 SMS but have 3 left.', needed: 5, left: 3 } },
    })
    const u = userEvent.setup()
    await u.type(await screen.findByLabelText('Message'), 'Hello')
    await u.click(await screen.findByRole('checkbox', { name: 'Client 1' }))
    await u.click(screen.getByRole('button', { name: 'Send SMS' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('You need 5 SMS but have 3 left.')
  })

  it('stops selecting at 1,000 customers and says so', async () => {
    setup(many(1001), usage(5000))
    const u = userEvent.setup()
    await u.type(await screen.findByLabelText('Message'), 'Hello')
    await u.click(await screen.findByRole('checkbox', { name: 'Select all with a phone' }))
    expect(screen.getByText('1000 customers × 1 SMS = 1000 of your 5000 left')).toBeInTheDocument()
    expect(screen.getByText('You can send to at most 1,000 customers at a time.')).toBeInTheDocument()
    expect(screen.getByRole('checkbox', { name: 'Client 1001' })).not.toBeChecked()
  }, 30000)
})
