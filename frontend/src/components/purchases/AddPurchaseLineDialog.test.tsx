import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { purchasesApi } from '@/api/purchases'
import { productsApi } from '@/api/products'
import AddPurchaseLineDialog from './AddPurchaseLineDialog'

vi.mock('@/api/purchases', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/purchases')>()
  return { ...actual, purchasesApi: { addItem: vi.fn() } }
})
vi.mock('@/api/products', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/products')>()
  return { ...actual, productsApi: { list: vi.fn() } }
})

const product = {
  id: 9, category_id: 1, name: 'Shampoo', sku: null, unit: 'pc', wholesale_threshold: 0,
  wholesale_price: '0', retail_price: '0', latest_cost: '1500.00', is_active: true, measure: 'piece',
}
const rice = { ...product, id: 10, name: 'Rice', measure: 'kg' }

function setup() {
  const onClose = vi.fn()
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <QueryClientProvider client={qc}>
      <AddPurchaseLineDialog purchaseId={3} onClose={onClose} />
    </QueryClientProvider>,
  )
  return { onClose }
}

describe('AddPurchaseLineDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(productsApi.list).mockResolvedValue({ data: { data: [product, rice] } } as never)
    vi.mocked(purchasesApi.addItem).mockResolvedValue({ data: { data: {} } } as never)
  })

  it('requires a product and a reason', async () => {
    const user = userEvent.setup()
    setup()
    await user.click(screen.getByRole('button', { name: 'Add line' }))
    expect(await screen.findByText('Reason is required')).toBeInTheDocument()
    expect(screen.getByText('Choose a product')).toBeInTheDocument()
    expect(purchasesApi.addItem).not.toHaveBeenCalled()
  })

  it('adds a line to the purchase', async () => {
    const user = userEvent.setup()
    const { onClose } = setup()
    await user.type(screen.getByLabelText('Product'), 'Sham')
    await user.click(await screen.findByRole('button', { name: /Shampoo/ }))
    expect(screen.getByLabelText('Unit cost (TZS)')).toHaveValue(1500)
    await user.clear(screen.getByLabelText('Quantity'))
    await user.type(screen.getByLabelText('Quantity'), '4')
    await user.type(screen.getByLabelText('Reason'), 'Forgot this line')
    await user.click(screen.getByRole('button', { name: 'Add line' }))
    await vi.waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(purchasesApi.addItem).toHaveBeenCalledWith(3, {
      product_id: 9, quantity: 4, unit_cost: 1500, reason: 'Forgot this line',
    })
  })

  it('accepts 7.5 for a kg product', async () => {
    const user = userEvent.setup()
    const { onClose } = setup()
    await user.type(screen.getByLabelText('Product'), 'Ri')
    await user.click(await screen.findByRole('button', { name: /Rice/ }))
    await user.clear(screen.getByLabelText('Quantity'))
    await user.type(screen.getByLabelText('Quantity'), '7.5')
    await user.type(screen.getByLabelText('Reason'), 'Forgot this line')
    await user.click(screen.getByRole('button', { name: 'Add line' }))
    await vi.waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(purchasesApi.addItem).toHaveBeenCalledWith(3, {
      product_id: 10, quantity: 7.5, unit_cost: 1500, reason: 'Forgot this line',
    })
  })

  it('refuses 7.5 for a piece product with an inline error and no request', async () => {
    const user = userEvent.setup()
    setup()
    await user.type(screen.getByLabelText('Product'), 'Sham')
    await user.click(await screen.findByRole('button', { name: /Shampoo/ }))
    await user.clear(screen.getByLabelText('Quantity'))
    await user.type(screen.getByLabelText('Quantity'), '7.5')
    await user.type(screen.getByLabelText('Reason'), 'Forgot this line')
    await user.click(screen.getByRole('button', { name: 'Add line' }))
    expect(await screen.findByText('Quantity must be a whole number of at least 1')).toBeInTheDocument()
    expect(purchasesApi.addItem).not.toHaveBeenCalled()
  })
})
