import { render, screen, within, waitFor, fireEvent } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { vi, describe, it, expect, beforeEach } from 'vitest'
import NewSalePage, { computeItem } from './NewSalePage'
import { productsApi, type Product } from '@/api/products'
import { stockApi } from '@/api/stock'
import { salesApi } from '@/api/sales'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { makeEntitlements, signIn } from '@/test/entitlements'
import { AuthProvider } from '@/contexts/AuthContext'

vi.mock('@/api/products', () => ({ productsApi: { list: vi.fn() } }))
vi.mock('@/api/clients', () => ({ clientsApi: { list: vi.fn().mockResolvedValue({ data: { data: [] } }) } }))
vi.mock('@/api/stock', () => ({ stockApi: { current: vi.fn() } }))
vi.mock('@/api/sales', () => ({ salesApi: { create: vi.fn().mockResolvedValue({ data: { data: { id: 1 } } }) } }))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn() },
}))

const kgProduct = { id: 5, name: 'Shea butter', measure: 'kg', retail_price: '1000', wholesale_price: '800', wholesale_threshold: '12.000' } as unknown as Product
const pieceProduct = { id: 6, name: 'Comb', measure: 'piece', retail_price: '500', wholesale_price: '400', wholesale_threshold: 5 } as unknown as Product

describe('computeItem with measured quantities', () => {
  it('stays retail at 11.999 and goes wholesale at 12', () => {
    expect(computeItem(kgProduct, 11.999, true).priceTier).toBe('retail')
    expect(computeItem(kgProduct, 12, true).priceTier).toBe('wholesale')
  })

  it('rounds line totals half-up to 2 decimals like the server', () => {
    const p = (price: string) => ({ ...kgProduct, retail_price: price, wholesale_threshold: '1000' }) as Product
    expect(computeItem(p('3000'), 0.125, true).lineTotal).toBe(375)
    expect(computeItem(p('333.33'), 0.333, true).lineTotal).toBe(111)
  })

  it('rounds exact half-cent ties up, like the server', () => {
    const p = (price: string) => ({ ...kgProduct, retail_price: price, wholesale_threshold: '1000' }) as Product
    expect(computeItem(p('5'), 0.435, true).lineTotal).toBe(2.18)
    expect(computeItem(p('4.35'), 0.5, true).lineTotal).toBe(2.18)
    expect(computeItem(p('16.74'), 0.25, true).lineTotal).toBe(4.19)
    expect(computeItem(p('100000000'), 999.999, true).lineTotal).toBe(99999900000)
  })
})

describe('NewSalePage by measure', () => {
  beforeEach(() => {
    localStorage.clear()
    vi.mocked(salesApi.create).mockClear()
    vi.mocked(paymentMethodsApi.list).mockResolvedValue({ data: { data: [{ id: 1, code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 1 }] } } as never)
    vi.mocked(productsApi.list).mockResolvedValue({ data: { data: [kgProduct, pieceProduct] } } as never)
    vi.mocked(stockApi.current).mockResolvedValue({ data: { data: [
      { location_id: 2, product_id: 5, current_stock: '10.000' },
      { location_id: 2, product_id: 6, current_stock: '4.000' },
    ] } } as never)
  })

  const open = async (name: string) => {
    signIn('seller', makeEntitlements(), { location_id: 2 })
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<MemoryRouter><QueryClientProvider client={qc}><AuthProvider><NewSalePage /></AuthProvider></QueryClientProvider></MemoryRouter>)
    await waitFor(() => expect(stockApi.current).toHaveBeenCalled())
    fireEvent.change(screen.getByPlaceholderText('Search products to add…'), { target: { value: name } })
    fireEvent.click(await screen.findByRole('button', { name: new RegExp(name) }))
    return screen.getByLabelText(`Quantity for ${name === 'Shea' ? 'Shea butter' : 'Comb'}`) as HTMLInputElement
  }
  const row = (input: HTMLElement) => within(input.closest('tr') as HTMLElement)

  it('a portion button sets the quantity and the rounded line total', async () => {
    const input = await open('Shea')
    fireEvent.click(row(input).getByRole('button', { name: '½' }))
    expect(input.value).toBe('0.5')
    expect(row(input).getByText('500')).toBeInTheDocument()
    fireEvent.click(row(input).getByRole('button', { name: '⅛' }))
    expect(input.value).toBe('0.125')
    expect(row(input).getByText('125')).toBeInTheDocument()
  })

  it('keeps what is typed, including partial decimals', async () => {
    const input = await open('Shea')
    fireEvent.change(input, { target: { value: '0.' } })
    expect(input.value).toBe('0.')
    fireEvent.change(input, { target: { value: '0.125' } })
    expect(input.value).toBe('0.125')
  })

  it('disables submit while a line is not a valid quantity', async () => {
    const input = await open('Shea')
    const submit = screen.getByRole('button', { name: /Record Sale/ })
    expect(submit).toBeEnabled()
    fireEvent.change(input, { target: { value: '0.1234' } })
    expect(submit).toBeDisabled()
    fireEvent.change(input, { target: { value: '0.123' } })
    expect(submit).toBeEnabled()
  })

  it('asks before selling more than the shop has; cancel restores, confirm keeps', async () => {
    const input = await open('Shea')
    fireEvent.change(input, { target: { value: '35' } })
    expect(screen.queryByRole('dialog')).toBeNull()
    fireEvent.blur(input)
    const dialog = screen.getByRole('dialog')
    expect(within(dialog).getByText('Sell 35 kg? The shop has 10 kg.')).toBeInTheDocument()
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }))
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(input.value).toBe('1')

    fireEvent.change(input, { target: { value: '35' } })
    fireEvent.blur(input)
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Sell anyway' }))
    expect(input.value).toBe('35')
    fireEvent.blur(input)
    expect(screen.queryByRole('dialog')).toBeNull() // asked once per value

    fireEvent.click(screen.getByRole('button', { name: /Record Sale/ }))
    await waitFor(() => expect(salesApi.create).toHaveBeenCalled())
    expect(vi.mocked(salesApi.create).mock.calls[0][0].items[0]).toMatchObject({ product_id: 5, quantity: 35 })
  })

  it('also asks on submit when the value was never blurred', async () => {
    const input = await open('Shea')
    fireEvent.change(input, { target: { value: '35' } })
    fireEvent.click(screen.getByRole('button', { name: /Record Sale/ }))
    expect(screen.getByRole('dialog')).toBeInTheDocument()
    expect(salesApi.create).not.toHaveBeenCalled()
  })

  it('piece products have no portion buttons, integer stepping and no prompt', async () => {
    const input = await open('Comb')
    expect(input).toHaveAttribute('type', 'number')
    expect(input).toHaveAttribute('step', '1')
    expect(row(input).queryByRole('button', { name: '½' })).toBeNull()
    fireEvent.change(input, { target: { value: '9' } })
    fireEvent.blur(input)
    expect(screen.queryByRole('dialog')).toBeNull()
  })
})
