import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AuthProvider } from '@/contexts/AuthContext'
import { productsApi } from '@/api/products'
import { makeEntitlements, signIn } from '@/test/entitlements'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import ProductFormPage from './ProductFormPage'

vi.mock('@/api/categories', () => ({
  categoriesApi: { list: () => Promise.resolve({ data: { data: [{ id: 3, name: 'Hair' }] } }) },
}))
vi.mock('@/api/products', () => ({
  productsApi: {
    list: () => new Promise(() => {}),
    show: () => new Promise(() => {}),
    create: vi.fn(() => Promise.resolve({ data: { data: {} } })),
    update: vi.fn(),
  },
}))

function renderForm(path = '/products/new') {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <AuthProvider>
        <MemoryRouter initialEntries={[path]}>
          <Routes>
            <Route path="/products/new" element={<ProductFormPage />} />
            <Route path="/products/:id/edit" element={<ProductFormPage />} />
          </Routes>
        </MemoryRouter>
      </AuthProvider>
    </QueryClientProvider>
  )
}

describe('ProductFormPage', () => {
  it('shows "New Product" heading in create mode', () => {
    renderForm('/products/new')
    expect(screen.getByRole('heading', { name: /new product/i })).toBeInTheDocument()
  })

  it('shows "Edit Product" heading in edit mode', () => {
    renderForm('/products/42/edit')
    expect(screen.getByRole('heading', { name: /edit product/i })).toBeInTheDocument()
  })
})

describe('ProductFormPage plan modules and limits', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('shows the wholesale fields with the wholesale_tier module', () => {
    signIn('admin', makeEntitlements())
    renderForm('/products/new')
    expect(screen.getByLabelText(/wholesale price/i)).toBeInTheDocument()
    expect(screen.getByLabelText(/wholesale qty threshold/i)).toBeInTheDocument()
  })

  it('hides the wholesale fields without the module and sends the retail price as wholesale', async () => {
    signIn('admin', makeEntitlements({ modules: ['customers'] }))
    renderForm('/products/new')
    expect(screen.queryByLabelText(/wholesale price/i)).toBeNull()
    expect(screen.queryByLabelText(/wholesale qty threshold/i)).toBeNull()

    const user = userEvent.setup()
    await screen.findByRole('option', { name: 'Hair' })
    await user.selectOptions(screen.getByLabelText(/category/i), '3')
    await user.type(screen.getByLabelText(/^name$/i), 'Wig')
    await user.type(screen.getByLabelText(/retail price/i), '1500')
    await user.click(screen.getByRole('button', { name: /create product/i }))
    await vi.waitFor(() => expect(productsApi.create).toHaveBeenCalledWith(
      expect.objectContaining({ retail_price: 1500, wholesale_price: 1500 }),
    ))
  })

  it('shows the plan limit message when the server refuses a new product', async () => {
    signIn('admin', makeEntitlements())
    const message = 'Your plan allows 2000 products. Contact Biashara Kidigit to add more.'
    vi.mocked(productsApi.create).mockRejectedValueOnce({
      response: { status: 422, data: { code: 'plan_limit_reached', limit: 'products', max: 2000, used: 2000, message } },
    })
    renderForm('/products/new')
    const user = userEvent.setup()
    await screen.findByRole('option', { name: 'Hair' })
    await user.selectOptions(screen.getByLabelText(/category/i), '3')
    await user.type(screen.getByLabelText(/^name$/i), 'Wig')
    await user.type(screen.getByLabelText(/wholesale price/i), '1000')
    await user.type(screen.getByLabelText(/retail price/i), '1500')
    await user.click(screen.getByRole('button', { name: /create product/i }))
    expect(await screen.findByText(message)).toBeInTheDocument()
  })

  it('prefills the threshold from the business default', () => {
    localStorage.setItem('auth_token', 't')
    localStorage.setItem('auth_user', JSON.stringify({
      id: 1, name: 'A', email: 'a@x', role: 'admin', location_id: null, is_active: true,
      business: { id: 1, name: 'Biz', default_wholesale_threshold: 24, entitlements: makeEntitlements() },
      created_at: '', updated_at: '',
    }))
    renderForm('/products/new')
    expect(screen.getByLabelText(/wholesale qty threshold/i)).toHaveValue(24)
  })

  it('disables prices and creating for a role without products.set_prices', () => {
    signIn('admin', makeEntitlements(), { permissions: ['products.manage', 'stock.view'] })
    renderForm('/products/new')
    expect(screen.getByLabelText(/retail price/i)).toBeDisabled()
    expect(screen.getByLabelText(/wholesale price/i)).toBeDisabled()
    expect(screen.getByRole('button', { name: /create product/i })).toBeDisabled()
    expect(screen.getByText(/cannot set prices/)).toBeInTheDocument()
  })
})
