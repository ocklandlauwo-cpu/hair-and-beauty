import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { toast } from 'sonner'
import { businessApi } from '@/api/business'
import { smsApi, type SmsUsage } from '@/api/sms'
import { usersApi } from '@/api/users'
import { rolesApi } from '@/api/roles'
import SmsCard from './SmsCard'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))
vi.mock('@/api/business', async (orig) => ({
  ...(await orig<typeof import('@/api/business')>()),
  businessApi: { updateSettings: vi.fn() },
}))
vi.mock('@/api/sms', async (orig) => ({
  ...(await orig<typeof import('@/api/sms')>()),
  smsApi: { usage: vi.fn(), messages: vi.fn(), sendToCustomers: vi.fn() },
}))
vi.mock('@/api/users', () => ({ usersApi: { list: vi.fn() } }))
vi.mock('@/api/roles', () => ({ rolesApi: { list: vi.fn() } }))

const usage = (over: Partial<SmsUsage> = {}): SmsUsage => ({
  enabled: true, allowance: 40, allowance_used: 28,
  topups: [{ entry_id: 1, quantity: 100, used: 0, left: 100, period_end: '2026-12-31' }], left: 112, ...over,
})

const user = (id: number, name: string, over: Record<string, unknown> = {}) => ({
  id, name, email: `${name}@x`, phone: '0712000000', role: 'admin', role_id: 10, is_active: true, location_id: null,
  created_at: '', updated_at: '', ...over,
})

function setup(opts: { usage?: SmsUsage; sms_summary?: { frequency: string; recipients: number[] }; messages?: unknown[] } = {}) {
  localStorage.setItem('auth_token', 't')
  localStorage.setItem('auth_user', JSON.stringify({
    id: 1, name: 'A', email: 'a@x', role: 'admin', is_active: true, location_id: null,
    business: { id: 1, name: 'Biz', sms_summary: opts.sms_summary ?? { frequency: 'off', recipients: [] } },
    created_at: '', updated_at: '',
  }))
  vi.mocked(smsApi.usage).mockResolvedValue({ data: { data: opts.usage ?? usage() } } as never)
  vi.mocked(smsApi.messages).mockResolvedValue({ data: { data: opts.messages ?? [], meta: { current_page: 1, last_page: 1, per_page: 50, total: 0 } } } as never)
  vi.mocked(rolesApi.list).mockResolvedValue({ data: { data: [
    { id: 10, name: 'Administrator', base_role: 'admin', is_builtin: true, locked: true, permissions: [], users_count: 3 },
    { id: 11, name: 'Manager', base_role: 'admin', is_builtin: false, locked: false, permissions: [], users_count: 1 },
  ] } } as never)
  vi.mocked(usersApi.list).mockResolvedValue({ data: { data: [
    user(1, 'Asha Admin'),
    user(2, 'Nophone Admin', { phone: null }),
    user(3, 'Inactive Admin', { is_active: false }),
    user(4, 'Custom Manager', { role_id: 11 }),
    user(5, 'Sam Seller', { role: 'seller', role_id: 12 }),
  ], meta: { current_page: 1, last_page: 1, per_page: 50, total: 5 } } } as never)
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><SmsCard /></AuthProvider></QueryClientProvider>)
}

describe('SmsCard', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('shows only a one-line plan note when the plan has no SMS', async () => {
    setup({ usage: usage({ enabled: false, allowance: 0, allowance_used: 0, topups: [], left: 0 }) })
    expect(await screen.findByText('SMS is available on the Business and Professional plans.')).toBeInTheDocument()
    expect(screen.queryByLabelText('Sales summary')).not.toBeInTheDocument()
  })

  it('shows this month usage with the top-up left', async () => {
    setup()
    expect(await screen.findByText('SMS this month: 28 of 40 used · 100 top-up left')).toBeInTheDocument()
  })

  it('shows the monthly cost of daily summaries', async () => {
    setup()
    await userEvent.selectOptions(await screen.findByLabelText('Sales summary'), 'daily')
    expect(screen.getByText('Daily summaries use about 30 SMS a month per person.')).toBeInTheDocument()
  })

  it('lists only active built-in Administrators with a phone', async () => {
    setup()
    expect(await screen.findByRole('checkbox', { name: /Asha Admin/ })).toBeInTheDocument()
    expect(screen.queryByRole('checkbox', { name: /Nophone Admin/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('checkbox', { name: /Inactive Admin/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('checkbox', { name: /Custom Manager/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('checkbox', { name: /Sam Seller/ })).not.toBeInTheDocument()
  })

  it('saves the frequency and recipients', async () => {
    setup()
    vi.mocked(businessApi.updateSettings).mockResolvedValue({ data: { data: { settings: {}, entitlements: {} } } } as never)
    const u = userEvent.setup()
    await u.selectOptions(await screen.findByLabelText('Sales summary'), 'weekly')
    await u.click(await screen.findByRole('checkbox', { name: /Asha Admin/ }))
    await u.click(screen.getByRole('button', { name: 'Save SMS settings' }))
    await vi.waitFor(() => expect(businessApi.updateSettings).toHaveBeenCalledWith({
      sms_summary_frequency: 'weekly', sms_summary_recipients: [1],
    }))
    expect(toast.success).toHaveBeenCalled()
  })

  it('shows the server error when saving Daily with no recipient', async () => {
    setup()
    vi.mocked(businessApi.updateSettings).mockRejectedValue({
      response: { status: 422, data: { message: 'Choose at least one Administrator to receive the summary.' } },
    })
    const u = userEvent.setup()
    await u.selectOptions(await screen.findByLabelText('Sales summary'), 'daily')
    await u.click(screen.getByRole('button', { name: 'Save SMS settings' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Choose at least one Administrator to receive the summary.')
  })

  it('lists the latest 10 messages with kind, recipient, SMS count and status', async () => {
    const rows = Array.from({ length: 12 }, (_, i) => ({
      id: 100 - i, kind: i === 0 ? 'summary' : 'customer', phone: '255712000000', label: `Person ${i}`,
      segments: 2, status: 'sent', error: null, created_at: '2026-12-08T10:00:00+03:00',
    }))
    rows[0] = { ...rows[0], status: 'failed', error: 'Beem down' }
    rows[1] = { ...rows[1], status: 'skipped', error: 'No phone number' }
    setup({ messages: rows })
    const list = await screen.findByRole('list', { name: 'Recent SMS' })
    const items = within(list).getAllByRole('listitem')
    expect(items).toHaveLength(10)
    expect(items[0]).toHaveTextContent('Summary failed to send')
    expect(items[1]).toHaveTextContent('No phone number')
    expect(items[2]).toHaveTextContent('Person 2')
    expect(items[2]).toHaveTextContent('2 SMS')
    expect(items[2]).toHaveTextContent('sent')
  })

  it('says the list cannot be loaded when roles are refused, and keeps saved recipients', async () => {
    setup({ sms_summary: { frequency: 'weekly', recipients: [1] } })
    vi.mocked(rolesApi.list).mockRejectedValue({ response: { status: 403, data: { message: 'Forbidden' } } })
    vi.mocked(businessApi.updateSettings).mockResolvedValue({ data: { data: { settings: {}, entitlements: {} } } } as never)
    expect(await screen.findByText("Can't load the Administrator list (needs Users or Roles access)")).toBeInTheDocument()
    expect(screen.queryByText(/No Administrator has a phone number/)).not.toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Save SMS settings' }))
    await vi.waitFor(() => expect(businessApi.updateSettings).toHaveBeenCalledWith({
      sms_summary_frequency: 'weekly', sms_summary_recipients: [1],
    }))
  })
})
