import { render, screen, within, waitFor, fireEvent } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { vi, describe, it, expect, beforeEach } from 'vitest'
import NewSalePage from './NewSalePage'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { productsApi } from '@/api/products'
import { salesApi } from '@/api/sales'
import { makeEntitlements, signIn } from '@/test/entitlements'
import { AuthProvider } from '@/contexts/AuthContext'

vi.mock('@/api/products', () => ({ productsApi: { list: vi.fn().mockResolvedValue({ data: { data: [] } }) } }))
vi.mock('@/api/clients', () => ({ clientsApi: { list: vi.fn().mockResolvedValue({ data: { data: [] } }) } }))
vi.mock('@/api/stock', () => ({ stockApi: { current: vi.fn().mockResolvedValue({ data: { data: [] } }) } }))
vi.mock('@/api/sales', () => ({ salesApi: { create: vi.fn().mockResolvedValue({ data: { data: { id: 1 } } }) } }))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn() },
}))

describe('NewSalePage payment methods', () => {
  beforeEach(() => {
    localStorage.clear()
    vi.mocked(paymentMethodsApi.list).mockResolvedValue({ data: { data: [
      { id: 1, code: 'crdb', name: 'CRDB', type: 'bank', is_active: true, sort_order: 1 },
      { id: 2, code: 'm_pesa', name: 'M-Pesa', type: 'mobile_money', is_active: true, sort_order: 2 },
      { id: 3, code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 3 },
    ] } } as never)
  })

  it('lists the business active methods from the API, grouped by type', async () => {
    signIn('seller', makeEntitlements(), { location_id: 2 })
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<MemoryRouter><QueryClientProvider client={qc}><AuthProvider><NewSalePage /></AuthProvider></QueryClientProvider></MemoryRouter>)
    const select = screen.getByLabelText('Payment Method')
    await waitFor(() => expect(within(select).getByRole('option', { name: 'M-Pesa' })).toBeInTheDocument())
    const groups = select.querySelectorAll('optgroup')
    expect(Array.from(groups).map(g => g.label)).toEqual(['Mobile money', 'Bank', 'Cash'])
    expect(within(groups[1] as HTMLElement).getByRole('option', { name: 'CRDB' })).toHaveValue('crdb')
    // No hard-coded network list.
    expect(within(select).queryByRole('option', { name: /AIRTEL|VODACOM|TIGO|NMB/ })).toBeNull()
    // The first method is the default.
    expect(select).toHaveValue('crdb')
    expect(paymentMethodsApi.list).toHaveBeenCalledWith()
  })

  it('disables the discount without sales.discount', async () => {
    signIn('seller', makeEntitlements(), { location_id: 2, permissions: ['sales.record', 'stock.view'] })
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<MemoryRouter><QueryClientProvider client={qc}><AuthProvider><NewSalePage /></AuthProvider></QueryClientProvider></MemoryRouter>)
    expect(screen.getByLabelText('Discount (TZS)')).toBeDisabled()
  })

  it('falls back to the legacy methods when /payment-methods fails (older backend) and can still submit', async () => {
    vi.mocked(paymentMethodsApi.list).mockRejectedValue(Object.assign(new Error('Not found'), { response: { status: 404 } }))
    vi.mocked(productsApi.list).mockResolvedValue({ data: { data: [
      { id: 7, name: 'Wig', retail_price: '1000', wholesale_price: '800', wholesale_threshold: 5 },
    ] } } as never)
    signIn('seller', makeEntitlements(), { location_id: 2 })
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<MemoryRouter><QueryClientProvider client={qc}><AuthProvider><NewSalePage /></AuthProvider></QueryClientProvider></MemoryRouter>)
    const select = screen.getByLabelText('Payment Method')
    await waitFor(() => expect(within(select).getByRole('option', { name: 'NMB' })).toBeInTheDocument())
    expect(within(select).queryByRole('option', { name: 'Loading…' })).toBeNull()
    expect(Array.from(select.querySelectorAll('option')).map(o => o.value).sort()).toEqual(['airtel', 'cash', 'nmb', 'tigo', 'vodacom'])
    expect(select).toHaveValue('nmb')

    fireEvent.change(screen.getByPlaceholderText('Search products to add…'), { target: { value: 'Wig' } })
    fireEvent.click(await screen.findByRole('button', { name: /Wig/ }))
    fireEvent.change(select, { target: { value: 'airtel' } })
    fireEvent.click(screen.getByRole('button', { name: /Record Sale/ }))
    await waitFor(() => expect(salesApi.create).toHaveBeenCalled())
    expect(vi.mocked(salesApi.create).mock.calls[0][0]).toMatchObject({ payment_method: 'airtel', items: [{ product_id: 7, quantity: 1 }] })
    expect(screen.queryByText('Choose a payment method.')).toBeNull()
  })
})
