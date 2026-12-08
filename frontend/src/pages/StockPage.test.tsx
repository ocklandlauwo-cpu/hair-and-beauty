import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { stockApi } from '@/api/stock'
import { makeEntitlements, signIn } from '@/test/entitlements'
import StockPage from './StockPage'

vi.mock('@/api/stock', async (orig) => {
  const actual = await orig<typeof import('@/api/stock')>()
  return {
    ...actual,
    stockApi: { current: vi.fn(), lowStockAlerts: vi.fn(), expiryAlerts: vi.fn(), movements: vi.fn(), adjust: vi.fn() },
  }
})
vi.mock('@/api/locations', () => ({
  locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) },
}))

const row = { location_id: 2, location_name: 'Shop A', location_type: 'shop', sku: null }
const rows = [
  { ...row, id: 1, product_id: 1, product_name: 'Braids', measure: 'piece', current_stock: '3.000' },
  { ...row, id: 2, product_id: 2, product_name: 'Rice', measure: 'kg', current_stock: '2.500' },
]

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={qc}>
      <AuthProvider><MemoryRouter><StockPage /></MemoryRouter></AuthProvider>
    </QueryClientProvider>,
  )
}

describe('StockPage quantities', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
    signIn('admin', makeEntitlements())
    vi.mocked(stockApi.current).mockResolvedValue({ data: { data: rows } } as never)
    vi.mocked(stockApi.adjust).mockResolvedValue({ data: { message: 'Stock adjusted', new_quantity: '1.125' } } as never)
  })

  it('shows a piece row as 3 and a kg row as 2.5 kg', async () => {
    renderPage()
    expect(await screen.findByText('2.5 kg')).toBeInTheDocument()
    expect(screen.getByText('3')).toBeInTheDocument()
    expect(screen.queryByText('3.000')).not.toBeInTheDocument()
    expect(screen.queryByText('2.500')).not.toBeInTheDocument()
  })

  it('adjusts a kg row to 1.125 and refuses 1.5 for a piece row', async () => {
    const user = userEvent.setup()
    renderPage()
    await user.click(await screen.findByRole('button', { name: /inventory/i }))

    await user.click(screen.getByRole('button', { name: 'Edit quantity for Braids at Shop A' }))
    await user.clear(screen.getByLabelText(/new quantity/i))
    await user.type(screen.getByLabelText(/new quantity/i), '1.5')
    await user.click(screen.getByRole('button', { name: 'Save' }))
    expect(screen.getByText('Quantity must be a whole number of 0 or more')).toBeInTheDocument()
    expect(stockApi.adjust).not.toHaveBeenCalled()
    await user.click(screen.getByRole('button', { name: 'Close' }))

    await user.click(screen.getByRole('button', { name: 'Edit quantity for Rice at Shop A' }))
    expect(screen.getByLabelText(/new quantity/i)).toHaveValue(2.5)
    await user.clear(screen.getByLabelText(/new quantity/i))
    await user.type(screen.getByLabelText(/new quantity/i), '1.125')
    await user.click(screen.getByRole('button', { name: 'Save' }))
    await vi.waitFor(() => expect(stockApi.adjust).toHaveBeenCalledWith({ product_id: 2, location_id: 2, new_quantity: 1.125, notes: undefined }))
  })
})
