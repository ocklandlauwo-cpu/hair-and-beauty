import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within, fireEvent } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { bestServicePrice } from '@/lib/pricing'
import { clientPricesApi } from '@/api/clientPrices'
import { servicesApi, type Service } from '@/api/services'
import type { Product } from '@/api/products'
import { makeEntitlements, signIn } from '@/test/entitlements'
import NewSalePage, { computeItem } from './sales/NewSalePage'
import ClientPricesModal from '@/components/ClientPricesModal'
import ServicesPage from './ServicesPage'

vi.setConfig({ testTimeout: 15_000 })

vi.mock('@/api/clientPrices', () => ({ clientPricesApi: { list: vi.fn(), set: vi.fn(), remove: vi.fn() } }))
vi.mock('@/api/services', async (orig) => ({
  ...(await orig<typeof import('@/api/services')>()),
  servicesApi: { list: vi.fn(), create: vi.fn(), update: vi.fn(), activities: vi.fn(() => Promise.resolve({ data: { data: [] } })), setActivitiesOff: vi.fn() },
}))
vi.mock('@/api/products', () => ({ productsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 9, name: 'A4 Paper' }] } })) } }))
vi.mock('@/api/assets', () => ({ assetsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))
vi.mock('@/api/clients', () => ({ clientsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 5, name: 'Mwanza Secondary', phone: null }] } })) } }))
vi.mock('@/api/stock', async (orig) => ({ ...(await orig<typeof import('@/api/stock')>()), stockApi: { current: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))
vi.mock('@/api/sales', () => ({ salesApi: { create: vi.fn() } }))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 1, code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 1 }] } })) },
}))

const print: Service = {
  id: 3, name: 'Print A4', activity: 'printing', activity_label: 'Printing', activity_on: true, charge_unit: 'page', price: '200.00',
  is_active: true, has_per_sheet: false, materials: [], tiers: [{ min_quantity: 100, price: '150.00' }, { min_quantity: 500, price: '120.00' }],
}
const paper = { id: 9, name: 'A4 Paper', measure: 'piece', retail_price: '25', wholesale_price: '25', wholesale_threshold: 1000, pack_name: 'Ream', pack_size: 500, pack_price: '12000' } as unknown as Product

function wrap(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(servicesApi.list).mockResolvedValue({ data: { data: [print] } } as never)
  vi.mocked(clientPricesApi.list).mockResolvedValue({ data: { data: [
    { id: 1, kind: 'service', product_id: null, service_id: 3, name: 'Print A4', unit: 'page', standard_price: '200.00', price: '130.00' },
  ] } } as never)
  vi.mocked(clientPricesApi.set).mockResolvedValue({ data: { data: {} } } as never)
})

describe('Price rule', () => {
  it('takes the lowest of the price, the bulk tier reached and the customer price', () => {
    expect(bestServicePrice(print, 99)).toEqual({ price: 200, label: null })
    expect(bestServicePrice(print, 100)).toEqual({ price: 150, label: 'bulk 100+' })
    expect(bestServicePrice(print, 50, 130)).toEqual({ price: 130, label: 'customer price' })
    expect(bestServicePrice(print, 600, 130)).toEqual({ price: 120, label: 'bulk 500+' })
  })

  it('prices a product at the customer price per unit, and a pack at that × its size', () => {
    expect(computeItem(paper, 10, true, 'base', 20)).toMatchObject({ unitPrice: 20, priceTier: 'customer', lineTotal: 200 })
    expect(computeItem(paper, 1, true, 'pack', 20)).toMatchObject({ unitPrice: 10000, priceTier: 'customer' })
    expect(computeItem(paper, 1, true, 'pack', 30)).toMatchObject({ unitPrice: 12000, priceTier: 'retail' })
  })
})

describe('Sale screen', () => {
  it('shows the customer price once the client is chosen', async () => {
    signIn('seller', makeEntitlements({ modules: ['customers'] }), { location_id: 4, business_type: 'stationery' })
    wrap(<NewSalePage />)
    const select = await screen.findByLabelText('Services')
    await within(select).findByRole('option', { name: /print a4/i })
    fireEvent.change(select, { target: { value: '3' } })
    fireEvent.change(screen.getByLabelText('Quantity for Print A4'), { target: { value: '50' } })
    expect(screen.getByRole('button', { name: /record sale — 10,000 tzs/i })).toBeInTheDocument()

    const client = screen.getByLabelText(/client/i)
    await within(client).findByRole('option', { name: /mwanza secondary/i })
    fireEvent.change(client, { target: { value: '5' } })
    expect(await screen.findByText('customer price')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /record sale — 6,500 tzs/i })).toBeInTheDocument()

    fireEvent.change(screen.getByLabelText('Quantity for Print A4'), { target: { value: '500' } })
    expect(await screen.findByText('bulk 500+')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /record sale — 60,000 tzs/i })).toBeInTheDocument()
  })
})

describe('Setting prices', () => {
  it('saves a service bulk price on the service form', async () => {
    vi.mocked(servicesApi.update).mockResolvedValue({ data: { data: print } } as never)
    signIn('admin', makeEntitlements({ modules: [] }), { business_type: 'stationery' })
    wrap(<ServicesPage />)
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Edit Print A4' }))
    const dialog = screen.getByRole('dialog', { name: 'Edit service' })
    expect(within(dialog).getByLabelText('From qty', { selector: '#sv-tier-qty-0' })).toHaveValue(100)
    await user.click(within(dialog).getByRole('button', { name: 'Remove bulk price 2' }))
    await user.click(within(dialog).getByRole('button', { name: 'Save changes' }))
    await waitFor(() => expect(servicesApi.update).toHaveBeenCalledWith(3, expect.objectContaining({ tiers: [{ min_quantity: 100, price: 150 }] })))
  })

  it('adds a customer price, offering only what the role may price', async () => {
    signIn('admin', makeEntitlements({ modules: ['customers'] }), { business_type: 'stationery', permissions: ['services.manage'] })
    wrap(<ClientPricesModal clientId={5} clientName="Mwanza Secondary" onClose={() => {}} />)
    const user = userEvent.setup()
    const dialog = screen.getByRole('dialog', { name: 'Prices for Mwanza Secondary' })
    expect(await within(dialog).findByText('130')).toBeInTheDocument()
    expect(within(dialog).queryByRole('option', { name: 'A product' })).toBeNull()
    await within(dialog).findByRole('option', { name: 'Print A4' })
    await user.selectOptions(within(dialog).getByLabelText('Service'), '3')
    await user.type(within(dialog).getByLabelText('Price'), '140')
    await user.click(within(dialog).getByRole('button', { name: 'Save' }))
    await waitFor(() => expect(clientPricesApi.set).toHaveBeenCalledWith(5, { service_id: 3, price: 140 }))
  })
})
