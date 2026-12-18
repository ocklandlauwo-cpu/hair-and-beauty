import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { assetsApi, type Asset } from '@/api/assets'
import { makeEntitlements, signIn } from '@/test/entitlements'
import EquipmentPage from './EquipmentPage'
import { StationerySection } from './DashboardPage'
import Sidebar from '@/components/layout/Sidebar'

vi.mock('@/api/assets', async (orig) => ({
  ...(await orig<typeof import('@/api/assets')>()),
  assetsApi: { list: vi.fn(), show: vi.fn(), create: vi.fn(), update: vi.fn(), addMaintenance: vi.fn() },
}))
vi.mock('@/api/locations', () => ({
  locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 4, name: 'Shop', type: 'shop', is_active: true }] } })) },
}))

const copier: Asset = {
  id: 1, location_id: 4, location_name: 'Shop', code: 'PC-01', name: 'Canon IR 2520', kind: 'photocopier', kind_label: 'Photocopier',
  serial_number: null, purchase_date: '2026-02-18', cost: '1200000.00', residual_value: '200000.00', useful_life_months: 50,
  warranty_expires_on: null, status: 'in_use', retired_on: null, has_bw_counter: true, has_colour_counter: false, notes: null,
  book_value: '1000000.00', next_due_on: '2026-12-17', maintenance_due: true,
}

function wrap(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(assetsApi.list).mockResolvedValue({ data: { data: [copier] } } as never)
  vi.mocked(assetsApi.show).mockResolvedValue({ data: { data: { ...copier, maintenance: [] } } } as never)
  vi.mocked(assetsApi.create).mockResolvedValue({ data: { data: copier } } as never)
  vi.mocked(assetsApi.addMaintenance).mockResolvedValue({ data: { data: {} } } as never)
  signIn('admin', makeEntitlements({ modules: [] }), { business_type: 'stationery' })
})

describe('Equipment page', () => {
  it('lists assets with book value and maintenance due, and the total value', async () => {
    wrap(<EquipmentPage />)
    expect(await screen.findByText('PC-01')).toBeInTheDocument()
    expect(screen.getByText('TZS 1,000,000', { selector: 'span' })).toBeInTheDocument()
    expect(screen.getByText('2026-12-17 (due)')).toBeInTheDocument()
  })

  it('adds a photocopier with its counters', async () => {
    wrap(<EquipmentPage />)
    const user = userEvent.setup()
    await screen.findByText('PC-01')
    await user.click(screen.getByRole('button', { name: /add asset/i }))
    const dialog = screen.getByRole('dialog', { name: 'Add asset' })
    await user.type(within(dialog).getByLabelText('Asset code'), 'PC-02')
    await user.type(within(dialog).getByLabelText('Name'), 'Ricoh MP 2014')
    await within(dialog).findByRole('option', { name: 'Shop' })
    await user.selectOptions(within(dialog).getByLabelText('Shop'), '4')
    await user.type(within(dialog).getByLabelText('Cost (TZS)'), '900000')
    await user.click(within(dialog).getByLabelText('Black & white'))
    await user.click(within(dialog).getByLabelText('Colour'))
    await user.click(within(dialog).getByRole('button', { name: 'Add asset' }))
    await waitFor(() => expect(assetsApi.create).toHaveBeenCalledWith(expect.objectContaining({
      code: 'PC-02', name: 'Ricoh MP 2014', kind: 'photocopier', location_id: 4, cost: 900000,
      residual_value: 0, useful_life_months: 60, has_bw_counter: true, has_colour_counter: true,
    })))
  })

  it('records maintenance with a cost and next due date', async () => {
    wrap(<EquipmentPage />)
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Maintenance for PC-01' }))
    const dialog = screen.getByRole('dialog', { name: 'Maintenance — PC-01' })
    expect(await within(dialog).findByText('No maintenance recorded yet.')).toBeInTheDocument()
    await user.type(within(dialog).getByLabelText('What was done'), 'Drum cleaned')
    await user.type(within(dialog).getByLabelText('Cost (TZS)'), '45000')
    await user.type(within(dialog).getByLabelText('Next due'), '2027-03-18')
    await user.click(within(dialog).getByRole('button', { name: 'Record maintenance' }))
    await waitFor(() => expect(assetsApi.addMaintenance).toHaveBeenCalledWith(1, expect.objectContaining({
      kind: 'service', description: 'Drum cleaned', cost: 45000, next_due_on: '2027-03-18',
    })))
  })
})

describe('Equipment on the dashboard and menu', () => {
  it('shows equipment value and what is due', () => {
    render(<StationerySection data={{
      today: { products: '0', services: '0' }, this_month: { products: '0', services: '0' }, services_by_activity_month: [],
      equipment: { asset_value: '1200000.00', maintenance_due: [{ asset_id: 1, code: 'PC-01', name: 'Canon', next_due_on: '2026-12-17', overdue: true }] },
    }} />)
    expect(screen.getByText('Equipment Value').nextSibling).toHaveTextContent('1,200,000')
    expect(screen.getByText('overdue 2026-12-17')).toBeInTheDocument()
  })

  it('shows the Equipment link to a stationery admin only', () => {
    wrap(<Sidebar isOpen onClose={() => {}} />)
    expect(screen.getByRole('link', { name: 'Equipment' })).toHaveAttribute('href', '/equipment')
  })

  it('hides it from a retail admin', () => {
    signIn('admin', makeEntitlements(), { business_type: 'retail' })
    wrap(<Sidebar isOpen onClose={() => {}} />)
    expect(screen.queryByRole('link', { name: 'Equipment' })).toBeNull()
  })
})
