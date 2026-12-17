import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AuthProvider } from '@/contexts/AuthContext'
import { productsApi } from '@/api/products'
import { categoriesApi } from '@/api/categories'
import { makeEntitlements, signIn } from '@/test/entitlements'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import ProductFormPage from './ProductFormPage'

vi.mock('@/api/categories', () => ({
  categoriesApi: {
    list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 3, name: 'Hair' }] } })),
    create: vi.fn(),
  },
}))
vi.mock('@/api/products', () => ({
  productsApi: {
    list: () => new Promise(() => {}),
    show: vi.fn(() => new Promise(() => {})),
    create: vi.fn(() => Promise.resolve({ data: { data: {} } })),
    update: vi.fn(() => Promise.resolve({ data: { data: {} } })),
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
    await user.selectOptions(screen.getByLabelText('Category'), '3')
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
    await user.selectOptions(screen.getByLabelText('Category'), '3')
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

describe('ProductFormPage sold-by measure', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  const product = (over: Record<string, unknown> = {}) => ({
    id: 7, category_id: 3, name: 'Shampoo', sku: null, unit: '', measure: 'piece',
    wholesale_threshold: '12.000', wholesale_price: '1000.00', retail_price: '1500.00',
    latest_cost: '500.00', is_active: true, has_stock_history: false, has_fractional_history: false,
    ...over,
  })
  const withModule = () => signIn('admin', makeEntitlements({
    modules: ['customers', 'wholesale_tier', 'measured_products'],
  }))
  const loadProduct = (over: Record<string, unknown> = {}) =>
    vi.mocked(productsApi.show).mockResolvedValue({ data: { data: product(over) } } as never)

  it('hides "Sold by" without the measured_products module', () => {
    signIn('admin', makeEntitlements())
    renderForm('/products/new')
    expect(screen.queryByLabelText(/sold by/i)).toBeNull()
  })

  it('shows "Sold by" with the module and sends the chosen measure on create', async () => {
    withModule()
    renderForm('/products/new')
    const user = userEvent.setup()
    expect(screen.getByLabelText(/sold by/i)).toHaveValue('piece')
    await screen.findByRole('option', { name: 'Hair' })
    await user.selectOptions(screen.getByLabelText('Category'), '3')
    await user.type(screen.getByLabelText(/^name$/i), 'Braids')
    await user.selectOptions(screen.getByLabelText(/sold by/i), 'kg')
    await user.type(screen.getByLabelText(/wholesale price/i), '1000')
    await user.type(screen.getByLabelText(/retail price/i), '1500')
    await user.click(screen.getByRole('button', { name: /create product/i }))
    await vi.waitFor(() => expect(productsApi.create).toHaveBeenCalledWith(
      expect.objectContaining({ measure: 'kg' }),
    ))
  })

  it('asks for confirmation before changing the measure of a product with stock history', async () => {
    withModule()
    loadProduct({ has_stock_history: true })
    renderForm('/products/7/edit')
    const user = userEvent.setup()
    await vi.waitFor(() => expect(screen.getByLabelText(/^name$/i)).toHaveValue('Shampoo'))
    await user.selectOptions(screen.getByLabelText(/sold by/i), 'kg')
    await user.click(screen.getByRole('button', { name: /save changes/i }))

    expect(await screen.findByText('Existing quantities of this product will be read as kg.')).toBeInTheDocument()
    expect(productsApi.update).not.toHaveBeenCalled()

    await user.click(screen.getByRole('button', { name: /confirm change/i }))
    await vi.waitFor(() => expect(productsApi.update).toHaveBeenCalledWith(
      7, expect.objectContaining({ measure: 'kg' }),
    ))
  })

  it('does not ask for confirmation when the measure is unchanged or there is no stock history', async () => {
    withModule()
    loadProduct({ has_stock_history: false })
    renderForm('/products/7/edit')
    const user = userEvent.setup()
    await vi.waitFor(() => expect(screen.getByLabelText(/^name$/i)).toHaveValue('Shampoo'))
    await user.selectOptions(screen.getByLabelText(/sold by/i), 'litre')
    await user.click(screen.getByRole('button', { name: /save changes/i }))
    await vi.waitFor(() => expect(productsApi.update).toHaveBeenCalledWith(
      7, expect.objectContaining({ measure: 'litre' }),
    ))
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('disables "Piece" with a note when the product has fractional history', async () => {
    withModule()
    loadProduct({ measure: 'kg', has_stock_history: true, has_fractional_history: true })
    renderForm('/products/7/edit')
    await vi.waitFor(() => expect(screen.getByLabelText(/sold by/i)).toHaveValue('kg'))
    expect(screen.getByRole('option', { name: /^piece$/i })).toBeDisabled()
    expect(screen.getByText(/fractional quantities/i)).toBeInTheDocument()
  })

  it('shows the API threshold "15.000" as 15', async () => {
    withModule()
    loadProduct({ wholesale_threshold: '15.000' })
    renderForm('/products/7/edit')
    await vi.waitFor(() => expect(screen.getByLabelText(/wholesale qty threshold/i)).toHaveValue(15))
    expect((screen.getByLabelText(/wholesale qty threshold/i) as HTMLInputElement).value).toBe('15')
  })

  it('keeps a decimal threshold step for a measured product after the module is switched off', async () => {
    signIn('admin', makeEntitlements({ modules: ['customers', 'wholesale_tier'] }))
    loadProduct({ measure: 'kg', wholesale_threshold: '2.500' })
    renderForm('/products/7/edit')
    await vi.waitFor(() => expect(screen.getByLabelText(/wholesale qty threshold/i)).toHaveValue(2.5))
    expect(screen.getByLabelText(/wholesale qty threshold/i)).toHaveAttribute('step', '0.001')
  })

  describe('adding a category from the form', () => {
    beforeEach(() => localStorage.clear())

    it('adds a new category and selects it', async () => {
      signIn('admin', makeEntitlements())
      vi.mocked(categoriesApi.create).mockResolvedValue({ data: { data: { id: 9, name: 'Hair oils' } } } as never)
      renderForm()
      await screen.findByRole('option', { name: 'Hair' })
      const u = userEvent.setup()
      await u.click(screen.getByRole('button', { name: 'Add a category' }))
      await u.type(screen.getByLabelText('New category'), '  Hair oils ')
      // From now on the server lists the new category too.
      vi.mocked(categoriesApi.list).mockResolvedValue({ data: { data: [{ id: 3, name: 'Hair' }, { id: 9, name: 'Hair oils' }] } } as never)
      await u.click(screen.getByRole('button', { name: 'Add' }))
      await waitFor(() => expect(categoriesApi.create).toHaveBeenCalledWith({ name: 'Hair oils' }))
      await waitFor(() => expect(screen.getByLabelText('Category')).toHaveValue('9'))
      expect(screen.getByRole('option', { name: 'Hair oils' })).toBeInTheDocument()
      expect(screen.queryByLabelText('New category')).toBeNull()
    })

    it('shows the server message for a name already used', async () => {
      signIn('admin', makeEntitlements())
      vi.mocked(categoriesApi.create).mockRejectedValue(Object.assign(new Error('x'), {
        isAxiosError: true, response: { status: 422, data: { message: 'The name has already been taken.' } },
      }))
      renderForm()
      const u = userEvent.setup()
      await u.click(await screen.findByRole('button', { name: 'Add a category' }))
      await u.type(screen.getByLabelText('New category'), 'Hair{Enter}')
      expect(await screen.findByRole('alert')).toHaveTextContent('The name has already been taken.')
    })

    it('hides the + button without categories.manage', async () => {
      signIn('admin', makeEntitlements(), { permissions: ['products.manage', 'products.set_prices'] })
      renderForm()
      await screen.findByRole('option', { name: 'Hair' })
      expect(screen.queryByRole('button', { name: 'Add a category' })).toBeNull()
    })
  })
})
