import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { wastageApi, type WastageEntry } from '@/api/wastage'
import { makeEntitlements, signIn } from '@/test/entitlements'
import WastagePage from './WastagePage'
import { StationerySection } from './DashboardPage'
import Sidebar from '@/components/layout/Sidebar'

vi.mock('@/api/wastage', async (orig) => ({
  ...(await orig<typeof import('@/api/wastage')>()),
  wastageApi: { list: vi.fn(), record: vi.fn(), approve: vi.fn(), reject: vi.fn(), reverse: vi.fn(), report: vi.fn() },
}))
vi.mock('@/api/products', () => ({ productsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 9, name: 'A4 Pouch' }] } })) } }))
vi.mock('@/api/locations', () => ({ locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 4, name: 'Shop', type: 'shop', is_active: true }] } })) } }))
vi.mock('@/api/users', () => ({ usersApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))
vi.mock('@/api/machineReadings', () => ({ machineReadingsApi: { sheet: vi.fn(() => Promise.resolve({ data: { data: { date: '2026-12-18', tolerance: 10, can_review: false, machines: [
  { asset_id: 1, code: 'PC-01', name: 'Canon', location_name: 'Shop', counters: [{ counter: 'bw', label: 'Black & white', suggested_opening: null, reading: null }] },
] } } })) } }))

const pending: WastageEntry = {
  id: 7, location_id: 4, location_name: 'Shop', entry_date: '2026-12-18', reason: 'damaged_pouch', reason_label: 'Damaged pouch',
  note: null, responsible_name: null, asset_code: null, counter: null, pages: 0, status: 'pending', recorded_by_name: 'Asha',
  decided_by_name: null, decided_at: null, decision_note: null, reverse_note: null, total_cost: null,
  lines: [{ product_id: 9, product_name: 'A4 Pouch', unit: 'pcs', quantity: '3.000', unit_cost: null }],
}

function wrap(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(wastageApi.list).mockResolvedValue({ data: { data: [pending] } } as never)
  vi.mocked(wastageApi.record).mockResolvedValue({ data: { data: pending } } as never)
  vi.mocked(wastageApi.approve).mockResolvedValue({ data: { data: pending } } as never)
  vi.mocked(wastageApi.reject).mockResolvedValue({ data: { data: pending } } as never)
})

describe('Wastage page', () => {
  it('lets a seller record wastage with a machine and pages, without decisions', async () => {
    signIn('seller', makeEntitlements({ modules: [] }), { location_id: 4, business_type: 'stationery', permissions: ['wastage.record', 'counters.record'] })
    wrap(<WastagePage />)
    const user = userEvent.setup()
    const form = await screen.findByRole('form', { name: 'Record wastage' })
    await user.selectOptions(within(form).getByLabelText('Reason'), 'paper_jam')
    await within(form).findByRole('option', { name: 'A4 Pouch' })
    await user.selectOptions(within(form).getByLabelText('Material'), '9')
    await user.clear(within(form).getByLabelText('Quantity'))
    await user.type(within(form).getByLabelText('Quantity'), '3')
    await within(form).findByRole('option', { name: 'PC-01 · Black & white' })
    await user.selectOptions(within(form).getByLabelText('Machine (optional)'), '1:bw')
    await user.type(within(form).getByLabelText('Pages on the counter'), '25')
    await user.click(within(form).getByRole('button', { name: 'Record wastage' }))
    await waitFor(() => expect(wastageApi.record).toHaveBeenCalledWith(expect.objectContaining({
      reason: 'paper_jam', asset_id: 1, counter: 'bw', pages: 25, lines: [{ product_id: 9, quantity: 3 }],
    })))
    expect(await screen.findByText('Pending')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Approve' })).toBeNull()
    expect(screen.queryByRole('tab', { name: 'Report' })).toBeNull()
  }, 15_000)

  it('asks for a note when the reason is Other', async () => {
    signIn('seller', makeEntitlements({ modules: [] }), { location_id: 4, business_type: 'stationery', permissions: ['wastage.record'] })
    wrap(<WastagePage />)
    const user = userEvent.setup()
    const form = await screen.findByRole('form', { name: 'Record wastage' })
    await user.selectOptions(within(form).getByLabelText('Reason'), 'other')
    await within(form).findByRole('option', { name: 'A4 Pouch' })
    await user.selectOptions(within(form).getByLabelText('Material'), '9')
    await user.click(within(form).getByRole('button', { name: 'Record wastage' }))
    expect(await within(form).findByRole('alert')).toHaveTextContent('Describe what was wasted')
    expect(wastageApi.record).not.toHaveBeenCalled()
  })

  it('lets the owner approve, and reject only with a note', async () => {
    signIn('admin', makeEntitlements({ modules: [] }), { business_type: 'stationery' })
    wrap(<WastagePage />)
    const user = userEvent.setup()
    const entry = await screen.findByRole('listitem', { name: 'Wastage 7' })
    expect(within(entry).getByRole('button', { name: 'Reject' })).toBeDisabled()
    await user.click(within(entry).getByRole('button', { name: 'Approve' }))
    await waitFor(() => expect(wastageApi.approve).toHaveBeenCalledWith(7, undefined))
    await user.type(within(entry).getByLabelText('Decision note for wastage 7'), 'Not wasted')
    await user.click(within(entry).getByRole('button', { name: 'Reject' }))
    await waitFor(() => expect(wastageApi.reject).toHaveBeenCalledWith(7, 'Not wasted'))
    expect(screen.getByRole('tab', { name: 'Report' })).toBeInTheDocument()
  })
})

describe('Wastage on the dashboard and menu', () => {
  it('shows entries to approve and this month\'s cost', () => {
    render(<StationerySection data={{
      today: { products: '0', services: '0' }, this_month: { products: '0', services: '0' }, services_by_activity_month: [],
      wastage: { pending: 3, this_month_cost: '1500.00' },
    }} />)
    expect(screen.getByText('Wastage to Approve').nextSibling).toHaveTextContent('3')
    expect(screen.getByText('Wastage This Month').nextSibling).toHaveTextContent('1,500')
  })

  it('shows Wastage to a stationery store keeper with the permission, not to retail', () => {
    signIn('store_keeper', makeEntitlements({ modules: [] }), { business_type: 'stationery', permissions: ['wastage.record'] })
    const { unmount } = wrap(<Sidebar isOpen onClose={() => {}} />)
    expect(screen.getByRole('link', { name: 'Wastage' })).toHaveAttribute('href', '/wastage')
    unmount()
    signIn('admin', makeEntitlements(), { business_type: 'retail' })
    wrap(<Sidebar isOpen onClose={() => {}} />)
    expect(screen.queryByRole('link', { name: 'Wastage' })).toBeNull()
  })
})
