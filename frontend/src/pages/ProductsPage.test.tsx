import { afterEach, describe, it, expect, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import ProductsPage from './ProductsPage'
import { productsApi } from '@/api/products'
import { makeEntitlements, signIn } from '@/test/entitlements'

// Prevent real API calls — default resolves to an unresolved promise (isLoading: true)
// unless a test overrides it via productsApi.list.mockResolvedValueOnce(...).
vi.mock('@/api/locations', () => ({ locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))
vi.mock('@/api/products', () => ({
  productsApi: { list: vi.fn(() => new Promise(() => {})) },
}))

function renderProductsPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <AuthProvider>
        <MemoryRouter>
          <ProductsPage />
        </MemoryRouter>
      </AuthProvider>
    </QueryClientProvider>
  )
}

describe('ProductsPage', () => {
  it('renders heading and search input', () => {
    renderProductsPage()
    expect(screen.getByRole('heading', { name: /products/i })).toBeInTheDocument()
    expect(screen.getByPlaceholderText(/search products/i)).toBeInTheDocument()
  })

  it('shows loading state when query is in flight', () => {
    renderProductsPage()
    expect(screen.getAllByText(/loading/i).length).toBeGreaterThan(0)
  })

  it('shows latest purchase cost, with a dash for products never purchased', async () => {
    vi.mocked(productsApi.list).mockResolvedValueOnce({
      data: {
        data: [
          { id: 1, category_id: 1, category_name: 'Hair Care', name: 'Never Purchased Product', sku: null, unit: 'piece', wholesale_threshold: 12, wholesale_price: '5000.00', retail_price: '8000.00', latest_cost: '0.00', is_active: true },
          { id: 2, category_id: 1, category_name: 'Hair Care', name: 'Purchased Product', sku: null, unit: 'piece', wholesale_threshold: 12, wholesale_price: '4000.00', retail_price: '7000.00', latest_cost: '3200.00', is_active: true },
        ],
        meta: { current_page: 1, last_page: 1, per_page: 50, total: 2 },
      },
    } as never)

    renderProductsPage()

    expect(await screen.findByText('Latest Purchase Cost (TZS)')).toBeInTheDocument()

    const purchasedRow = (await screen.findByText('Purchased Product')).closest('tr')
    expect(purchasedRow).not.toBeNull()
    expect(purchasedRow!.textContent).toContain('3,200')

    const neverPurchasedRow = screen.getByText('Never Purchased Product').closest('tr')
    expect(neverPurchasedRow).not.toBeNull()
    expect(neverPurchasedRow!.textContent).toContain('—')
  })

  describe('wholesale columns', () => {
    const page = {
      data: {
        data: [{ id: 3, category_id: 1, category_name: 'Hair Care', name: 'Wig', sku: null, unit: 'piece', measure: 'piece', wholesale_threshold: 12, wholesale_price: '40000.00', retail_price: '55000.00', latest_cost: '0.00', is_active: true }],
        meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 },
      },
    }
    afterEach(() => localStorage.clear())

    it('lists retail, wholesale and threshold for a Wholesale & Retail business', async () => {
      signIn('admin', makeEntitlements({ modules: ['wholesale_tier'] }))
      vi.mocked(productsApi.list).mockResolvedValueOnce(page as never)
      renderProductsPage()
      await screen.findByText('Wig')
      expect(screen.getByText('Retail (TZS)')).toBeInTheDocument()
      expect(screen.getByText('Wholesale (TZS)')).toBeInTheDocument()
      expect(screen.getByText('Wholesale Qty')).toBeInTheDocument()
    })

    it('lists the retail price only for a Retail business', async () => {
      signIn('admin', makeEntitlements({ modules: [] }))
      vi.mocked(productsApi.list).mockResolvedValueOnce(page as never)
      renderProductsPage()
      await screen.findByText('Wig')
      expect(screen.getByText('Retail (TZS)')).toBeInTheDocument()
      expect(screen.queryByText('Wholesale (TZS)')).not.toBeInTheDocument()
      expect(screen.queryByText('Wholesale Qty')).not.toBeInTheDocument()
    })
  })

  describe('sub-tabs', () => {
    afterEach(() => localStorage.clear())

    it('has New Product and Migration of Products for someone who may migrate', async () => {
      signIn('admin', makeEntitlements())
      renderProductsPage()
      expect(screen.getByRole('tab', { name: 'New Product' })).toBeInTheDocument()
      await userEvent.setup().click(screen.getByRole('tab', { name: 'Migration of Products' }))
      expect(screen.getByRole('tab', { name: 'Import from Excel' })).toBeInTheDocument()
      expect(screen.getByRole('button', { name: /download sample file/i })).toBeInTheDocument()
    })

    it('hides Migration of Products without the stock permission', () => {
      signIn('admin', makeEntitlements(), { permissions: ['products.manage', 'products.set_prices'] })
      renderProductsPage()
      expect(screen.getByRole('tab', { name: 'New Product' })).toBeInTheDocument()
      expect(screen.queryByRole('tab', { name: 'Migration of Products' })).toBeNull()
    })
  })
})
