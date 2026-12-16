import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, fireEvent, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import ProductSaleRatePage from './ProductSaleRatePage'
import { reportsApi } from '@/api/reports'

vi.mock('@/api/reports', () => ({ reportsApi: { productSaleRate: vi.fn() } }))
vi.mock('@/api/locations', () => ({
  locationsApi: { list: vi.fn().mockResolvedValue({ data: { data: [
    { id: 1, name: 'Main Store', type: 'store' }, { id: 4, name: 'GOBA', type: 'shop' }, { id: 6, name: 'MAWASILIANO', type: 'shop' },
  ] } }) },
}))

const rows = [
  { product_id: 1, product_name: 'Brazilian Wig', measure: 'piece', category_name: 'Hair', units_sold: '6.00', units_pct: 75, revenue: '6000.00', revenue_pct: 37.5, sales_count: 1 },
  { product_id: 2, product_name: 'Shea Butter', measure: 'piece', category_name: 'Cosmetics', units_sold: '2.00', units_pct: 25, revenue: '10000.00', revenue_pct: 62.5, sales_count: 1 },
]
const meta = { total_units: '8.00', total_revenue: '16000.00', sales_count: 2, product_count: 2 }

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><MemoryRouter><ProductSaleRatePage /></MemoryRouter></QueryClientProvider>)
}

beforeEach(() => {
  vi.mocked(reportsApi.productSaleRate).mockReset().mockResolvedValue({ data: { data: rows, meta } } as never)
})

describe('ProductSaleRatePage', () => {
  it('shows each product with its share of units and revenue, and the totals', async () => {
    renderPage()
    expect(await screen.findByText('Brazilian Wig')).toBeInTheDocument()
    expect(screen.getByText('75.00%')).toBeInTheDocument()
    expect(screen.getByText('62.50%')).toBeInTheDocument()
    expect(screen.getByText('TZS 16,000')).toBeInTheDocument()
    expect(screen.getByText('Products sold').nextSibling).toHaveTextContent('2')
  })

  it('lists only shops in the shop filter and refetches by shop and dates', async () => {
    renderPage()
    await screen.findByText('Brazilian Wig')
    const select = screen.getByLabelText('Shop')
    await waitFor(() => expect(screen.getByRole('option', { name: 'GOBA' })).toBeInTheDocument())
    expect(screen.queryByRole('option', { name: 'Main Store' })).not.toBeInTheDocument()
    fireEvent.change(select, { target: { value: '6' } })
    await waitFor(() => expect(reportsApi.productSaleRate).toHaveBeenLastCalledWith(expect.objectContaining({ location_id: 6 })))
    fireEvent.change(screen.getByLabelText('From'), { target: { value: '2026-01-01' } })
    await waitFor(() => expect(reportsApi.productSaleRate).toHaveBeenLastCalledWith(expect.objectContaining({ from: '2026-01-01', location_id: 6 })))
  })

  it('finds a product by name without a new request', async () => {
    renderPage()
    await screen.findByText('Brazilian Wig')
    const calls = vi.mocked(reportsApi.productSaleRate).mock.calls.length
    fireEvent.change(screen.getByLabelText('Find product'), { target: { value: 'shea' } })
    expect(screen.queryByText('Brazilian Wig')).not.toBeInTheDocument()
    expect(screen.getByText('Shea Butter')).toBeInTheDocument()
    expect(vi.mocked(reportsApi.productSaleRate).mock.calls.length).toBe(calls)
  })
})
