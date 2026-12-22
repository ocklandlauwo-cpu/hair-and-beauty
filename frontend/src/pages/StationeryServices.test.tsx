import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, fireEvent, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { servicesApi, type Service } from '@/api/services'
import { productsApi } from '@/api/products'
import { salesApi } from '@/api/sales'
import { stockApi } from '@/api/stock'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { makeEntitlements, signIn } from '@/test/entitlements'
import ServicesPage from './ServicesPage'
import NewSalePage from './sales/NewSalePage'
import Sidebar from '@/components/layout/Sidebar'

vi.mock('@/api/services', async (orig) => ({
  ...(await orig<typeof import('@/api/services')>()),
  servicesApi: { list: vi.fn(), create: vi.fn(), update: vi.fn(), activities: vi.fn(), setActivitiesOff: vi.fn() },
}))
vi.mock('@/api/products', () => ({ productsApi: { list: vi.fn() } }))
vi.mock('@/api/assets', () => ({ assetsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))
vi.mock('@/api/clients', () => ({ clientsApi: { list: vi.fn().mockResolvedValue({ data: { data: [] } }) } }))
vi.mock('@/api/stock', async (orig) => ({ ...(await orig<typeof import('@/api/stock')>()), stockApi: { current: vi.fn() } }))
vi.mock('@/api/sales', () => ({ salesApi: { create: vi.fn().mockResolvedValue({ data: { data: { id: 1 } } }) } }))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn() },
}))

const printA4: Service = {
  id: 3, name: 'Print A4 B/W', activity: 'printing', activity_label: 'Printing', activity_on: true, charge_unit: 'page',
  price: '200.00', is_active: true, has_per_sheet: true,
  materials: [{ product_id: 7, product_name: 'A4 Paper', unit: 'sheet', quantity: '1.000', per_sheet: true }],
}
const activities = [
  { code: 'printing', label: 'Printing', is_on: true, services: 1 },
  { code: 'scanning', label: 'Scanning', is_on: true, services: 0 },
]

function wrap(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(servicesApi.list).mockResolvedValue({ data: { data: [printA4] } } as never)
  vi.mocked(servicesApi.activities).mockResolvedValue({ data: { data: activities } } as never)
  vi.mocked(servicesApi.create).mockResolvedValue({ data: { data: printA4 } } as never)
  vi.mocked(servicesApi.setActivitiesOff).mockResolvedValue({ data: { data: activities } } as never)
  vi.mocked(productsApi.list).mockResolvedValue({ data: { data: [{ id: 7, name: 'A4 Paper', retail_price: '50', measure: 'piece' }] } } as never)
  vi.mocked(paymentMethodsApi.list).mockResolvedValue({ data: { data: [{ id: 1, code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 1 }] } } as never)
  vi.mocked(stockApi.current).mockResolvedValue({ data: { data: [] } } as never)
})

describe('Services page', () => {
  it('adds a service with its recipe', async () => {
    signIn('admin', makeEntitlements({ modules: [] }), { business_type: 'stationery' })
    wrap(<ServicesPage />)
    const user = userEvent.setup()
    expect(await screen.findByText('Print A4 B/W')).toBeInTheDocument()
    expect(screen.getByText('1 × A4 Paper (per sheet)')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: /add service/i }))
    const dialog = screen.getByRole('dialog', { name: 'Add service' })
    await user.type(within(dialog).getByLabelText('Name'), 'Lamination A4')
    await user.selectOptions(within(dialog).getByLabelText('Activity'), 'lamination')
    await user.selectOptions(within(dialog).getByLabelText('Charged per'), 'piece')
    await user.type(within(dialog).getByLabelText(/price/i), '1000')
    await user.click(within(dialog).getByRole('button', { name: /add material/i }))
    await within(dialog).findByRole('option', { name: 'A4 Paper' })
    await user.selectOptions(within(dialog).getByLabelText('Product'), '7')
    await user.click(within(dialog).getByRole('button', { name: 'Add service' }))
    await waitFor(() => expect(servicesApi.create).toHaveBeenCalledWith({
      name: 'Lamination A4', activity: 'lamination', charge_unit: 'piece', price: 1000, is_active: true,
      materials: [{ product_id: 7, quantity: 1, per_sheet: false }],
      asset_id: null, counter: null, clicks_per_unit: 1, tiers: [],
    }))
  }, 15_000) // types through a long form: slow under a full parallel run

  it('switches an activity off', async () => {
    signIn('admin', makeEntitlements({ modules: [] }), { business_type: 'stationery' })
    wrap(<ServicesPage />)
    fireEvent.click(await screen.findByRole('checkbox', { name: /scanning/i }))
    await waitFor(() => expect(servicesApi.setActivitiesOff).toHaveBeenCalledWith(['scanning']))
  })
})

describe('Selling a service', () => {
  it('adds a duplex service line and sends it with the sale', async () => {
    signIn('seller', makeEntitlements({ modules: [] }), { location_id: 2, business_type: 'stationery' })
    wrap(<NewSalePage />)
    const select = await screen.findByLabelText('Services')
    await within(select).findByRole('option', { name: /print a4 b\/w/i })
    fireEvent.change(select, { target: { value: '3' } })
    fireEvent.change(screen.getByLabelText('Quantity for Print A4 B/W'), { target: { value: '5' } })
    fireEvent.click(screen.getByLabelText('Duplex for Print A4 B/W'))
    expect(screen.getByRole('button', { name: /record sale — 1,000 tzs/i })).toBeEnabled()
    await waitFor(() => expect(screen.getByLabelText(/payment method/i)).toHaveValue('cash'))
    fireEvent.click(screen.getByRole('button', { name: /record sale/i }))
    await waitFor(() => expect(salesApi.create).toHaveBeenCalledWith(expect.objectContaining({
      items: [], services: [{ service_id: 3, quantity: 5, duplex: true }],
    })))
  })

  it('shows no services on a retail sale', async () => {
    signIn('seller', makeEntitlements(), { location_id: 2, business_type: 'retail' })
    wrap(<NewSalePage />)
    await waitFor(() => expect(stockApi.current).toHaveBeenCalled())
    expect(screen.queryByLabelText('Services')).toBeNull()
    expect(servicesApi.list).not.toHaveBeenCalled()
  })
})

describe('Services menu link', () => {
  const open = async () => {
    wrap(<Sidebar isOpen onClose={() => {}} />)
    await userEvent.setup().click(screen.getByRole('button', { name: 'Settings' }))
  }

  it('is shown to a stationery admin', async () => {
    signIn('admin', makeEntitlements({ modules: [] }), { business_type: 'stationery' })
    await open()
    expect(screen.getByRole('link', { name: 'Services' })).toHaveAttribute('href', '/services')
  })

  it('is hidden from a retail admin', async () => {
    signIn('admin', makeEntitlements(), { business_type: 'retail' })
    await open()
    expect(screen.queryByRole('link', { name: 'Services' })).toBeNull()
  })
})
