import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { productsApi, type Product } from '@/api/products'
import { purchasesApi } from '@/api/purchases'
import { salesApi } from '@/api/sales'
import { stockApi } from '@/api/stock'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { makeEntitlements, signIn } from '@/test/entitlements'
import ProductFormPage from './ProductFormPage'
import NewPurchasePage from '../purchases/NewPurchasePage'
import NewSalePage, { computeItem } from '../sales/NewSalePage'

vi.mock('@/api/categories', () => ({
  categoriesApi: {
    list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 3, name: 'Paper' }] } })),
    create: vi.fn(),
  },
}))
vi.mock('@/api/products', () => ({
  productsApi: {
    list: vi.fn(),
    show: vi.fn(() => new Promise(() => {})),
    create: vi.fn(() => Promise.resolve({ data: { data: {} } })),
    update: vi.fn(() => Promise.resolve({ data: { data: {} } })),
  },
}))
vi.mock('@/api/locations', () => ({
  locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 4, name: 'Shop', type: 'shop', is_active: true }] } })) },
}))
vi.mock('@/api/purchases', () => ({ purchasesApi: { create: vi.fn(() => Promise.resolve({ data: { data: {} } })) } }))
vi.mock('@/api/clients', () => ({ clientsApi: { list: vi.fn().mockResolvedValue({ data: { data: [] } }) } }))
vi.mock('@/api/stock', () => ({ stockApi: { current: vi.fn() } }))
vi.mock('@/api/sales', () => ({ salesApi: { create: vi.fn().mockResolvedValue({ data: { data: { id: 1 } } }) } }))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn() },
}))

const paper = {
  id: 7, name: 'A4 Paper', unit: 'sheet', measure: 'piece', retail_price: '25', wholesale_price: '25', wholesale_threshold: 1000,
  latest_cost: '20', pack_name: 'Ream', pack_size: 500, pack_price: '12000', category_name: 'Paper',
} as unknown as Product

const stationeryEnt = () => makeEntitlements({ modules: [] })

function wrap(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(productsApi.list).mockResolvedValue({ data: { data: [paper] } } as never)
})

describe('Stationery product form', () => {
  it('hides the stationery fields for a retail business', () => {
    signIn('admin', makeEntitlements(), { business_type: 'retail' })
    wrap(<ProductFormPage />)
    expect(screen.queryByLabelText(/pack name/i)).toBeNull()
    expect(screen.queryByLabelText(/brand/i)).toBeNull()
  })

  it('sends the pack and details for a stationery business', async () => {
    signIn('admin', stationeryEnt(), { business_type: 'stationery' })
    wrap(<ProductFormPage />)
    const user = userEvent.setup()
    await screen.findByRole('option', { name: 'Paper' })
    await user.selectOptions(screen.getByLabelText('Category'), '3')
    await user.type(screen.getByLabelText(/^name$/i), 'A4 Paper')
    await user.type(screen.getByLabelText(/retail price/i), '25')
    await user.type(screen.getByLabelText(/brand/i), 'Double A')
    await user.type(screen.getByLabelText(/^size/i), 'A4')
    await user.selectOptions(screen.getByLabelText(/used for/i), 'both')
    await user.type(screen.getByLabelText(/pack name/i), 'Ream')
    await user.type(screen.getByLabelText(/units per pack/i), '500')
    await user.type(screen.getByLabelText(/pack price/i), '12000')
    await user.click(screen.getByRole('button', { name: /create product/i }))
    await waitFor(() => expect(productsApi.create).toHaveBeenCalledWith(expect.objectContaining({
      brand: 'Double A', size: 'A4', usage: 'both', pack_name: 'Ream', pack_size: 500, pack_price: 12000,
    })))
  })

  it('asks for the pack name when a pack size is given', async () => {
    signIn('admin', stationeryEnt(), { business_type: 'stationery' })
    wrap(<ProductFormPage />)
    const user = userEvent.setup()
    await screen.findByRole('option', { name: 'Paper' })
    await user.selectOptions(screen.getByLabelText('Category'), '3')
    await user.type(screen.getByLabelText(/^name$/i), 'A4 Paper')
    await user.type(screen.getByLabelText(/retail price/i), '25')
    await user.type(screen.getByLabelText(/units per pack/i), '500')
    await user.click(screen.getByRole('button', { name: /create product/i }))
    expect(await screen.findByText(/enter the pack name/i)).toBeInTheDocument()
    expect(productsApi.create).not.toHaveBeenCalled()
  })
})

describe('Stationery purchase by pack', () => {
  it('prices the line per pack and sends unit pack', async () => {
    signIn('admin', stationeryEnt(), { business_type: 'stationery' })
    wrap(<NewPurchasePage />)
    const user = userEvent.setup()
    await user.type(screen.getByPlaceholderText(/search products/i), 'A4')
    await user.click(await screen.findByRole('button', { name: /a4 paper/i }))
    await user.selectOptions(screen.getByLabelText(/buy by/i), 'pack')
    expect(screen.getByLabelText(/cost/i)).toHaveValue(10000)
    const qty = screen.getByLabelText(/^qty/i)
    await user.clear(qty)
    await user.type(qty, '2')
    expect(screen.getByText(/= 1,000 into stock/)).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: /record purchase/i }))
    await waitFor(() => expect(purchasesApi.create).toHaveBeenCalledWith(expect.objectContaining({
      items: [expect.objectContaining({ product_id: 7, quantity: 2, unit_cost: 10000, unit: 'pack' })],
    })))
  })
})

describe('Stationery sale by pack', () => {
  it('computeItem prices a pack at the pack price, never wholesale', () => {
    const line = computeItem(paper, 3, true, 'pack')
    expect(line).toMatchObject({ unitPrice: 12000, lineTotal: 36000, priceTier: 'retail', sellUnit: 'pack' })
  })

  it('sells a pack and sends unit pack', async () => {
    vi.mocked(paymentMethodsApi.list).mockResolvedValue({ data: { data: [{ id: 1, code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 1 }] } } as never)
    vi.mocked(stockApi.current).mockResolvedValue({ data: { data: [{ location_id: 2, product_id: 7, current_stock: '2000.000' }] } } as never)
    signIn('seller', stationeryEnt(), { location_id: 2, business_type: 'stationery' })
    wrap(<NewSalePage />)
    await waitFor(() => expect(stockApi.current).toHaveBeenCalled())
    fireEvent.change(screen.getByPlaceholderText('Search products to add…'), { target: { value: 'A4' } })
    fireEvent.click(await screen.findByRole('button', { name: /a4 paper/i }))
    fireEvent.change(screen.getByLabelText('Sell A4 Paper by'), { target: { value: 'pack' } })
    expect(screen.getByLabelText('Unit price for A4 Paper')).toHaveValue(12000)
    await waitFor(() => expect(screen.getByRole('combobox', { name: /payment method/i })).toHaveValue('cash'))
    fireEvent.click(screen.getByRole('button', { name: /complete sale|record sale|charge/i }))
    await waitFor(() => expect(salesApi.create).toHaveBeenCalledWith(expect.objectContaining({
      items: [{ product_id: 7, quantity: 1, unit_price: undefined, unit: 'pack' }],
    })))
  })
})
