import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import SaloonCenterPage from './SaloonCenterPage'
import type { User } from '@/types'
import { saloonSalesApi } from '@/api/saloonSales'

// AuthProvider defaults to unauthenticated (no "Log Sale" button would render) unless
// localStorage already has a user — matches the pattern in AuthContext.test.tsx.
const sellerUser: User = { id: 1, name: 'Seller One', email: 'seller@test.com', role: 'seller', location_id: 1, is_active: true, created_at: '', updated_at: '' }

beforeEach(() => {
  localStorage.setItem('auth_user', JSON.stringify(sellerUser))
})

vi.mock('@/api/saloonSales', () => ({
  saloonSalesApi: {
    list: vi.fn(() => Promise.resolve({
      data: {
        data: [
          { id: 1, sale_date: '2026-08-31', provider_name: 'Jane', service_name: 'Kuosha', product_name: null, product_quantity: null, product_measure: null, amount: '5000.00', location_name: 'Shop A' },
          { id: 2, sale_date: '2026-08-31', provider_name: 'Jane', service_name: 'Kusuka', product_name: 'Henna', product_quantity: '0.250', product_measure: 'kg', amount: '8000.00', location_name: 'Shop A' },
          { id: 3, sale_date: '2026-08-31', provider_name: 'Jane', service_name: 'Kusuka', product_name: 'Braid Pack', product_quantity: '3.000', product_measure: 'piece', amount: '9000.00', location_name: 'Shop A' },
        ],
        meta: { current_page: 1, last_page: 1, per_page: 50, total: 3 },
      },
    })),
    create: vi.fn(() => Promise.resolve({ data: { data: {} } })),
  },
}))
vi.mock('@/api/providers', () => ({
  providersApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 1, name: 'Jane', phone: null, is_active: true }] } })) },
}))
vi.mock('@/api/saloonServices', () => ({
  saloonServicesApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 1, name: 'Kuosha', is_active: true }, { id: 2, name: 'Kusuka', is_active: true, uses_product: true }] } })) },
}))
vi.mock('@/api/products', () => ({
  productsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [
    { id: 5, name: 'Henna', measure: 'kg', is_active: true },
    { id: 6, name: 'Braid Pack', measure: 'piece', is_active: true },
  ] } })) },
}))
vi.mock('@/api/locations', () => ({
  locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 1, name: 'Shop A', type: 'shop', is_active: true }] } })) },
}))

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <AuthProvider>
        <SaloonCenterPage />
      </AuthProvider>
    </QueryClientProvider>
  )
}

describe('SaloonCenterPage', () => {
  it('renders heading and the list of logged services', async () => {
    renderPage()
    expect(screen.getByRole('heading', { name: /saloon center/i })).toBeInTheDocument()
    expect(await screen.findAllByText('Jane')).toHaveLength(3)
    expect(screen.getByText('Kuosha')).toBeInTheDocument()
    expect(screen.getByText('0.25 kg')).toBeInTheDocument()
    expect(screen.getByText('3')).toBeInTheDocument()
    expect(screen.queryByText('3.000')).not.toBeInTheDocument()
  })

  it('opens the Log Sale modal', async () => {
    renderPage()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: /log sale/i }))
    expect(screen.getByRole('heading', { name: /log saloon sale/i })).toBeInTheDocument()
  })

  async function fillProductSale(product: string, qty: string) {
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: /log sale/i }))
    await user.selectOptions(screen.getByLabelText('Provider'), await screen.findByRole('option', { name: 'Jane' }))
    await user.selectOptions(screen.getByLabelText('Service'), screen.getByRole('option', { name: 'Kusuka' }))
    await user.selectOptions(screen.getByLabelText(/^Product/), await screen.findByRole('option', { name: product }))
    await user.clear(screen.getByLabelText('Quantity'))
    await user.type(screen.getByLabelText('Quantity'), qty)
    await user.type(screen.getByLabelText('Amount (TZS)'), '8000')
    await user.click(screen.getAllByRole('button', { name: 'Log Sale' }).at(-1)!)
  }

  it('accepts 0.25 for a kg product', async () => {
    vi.mocked(saloonSalesApi.create).mockClear()
    renderPage()
    await fillProductSale('Henna', '0.25')
    await vi.waitFor(() => expect(saloonSalesApi.create).toHaveBeenCalledWith(expect.objectContaining({ product_id: 5, product_quantity: 0.25 })))
  })

  it('refuses 0.25 for a piece product', async () => {
    vi.mocked(saloonSalesApi.create).mockClear()
    renderPage()
    await fillProductSale('Braid Pack', '0.25')
    expect(await screen.findByText('Quantity must be a whole number of at least 1')).toBeInTheDocument()
    expect(saloonSalesApi.create).not.toHaveBeenCalled()
  })
})
