import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { purchasesApi, type Availability, type PurchaseDetail } from '@/api/purchases'
import DeletePurchaseDialog from './DeletePurchaseDialog'

vi.mock('@/api/purchases', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/purchases')>()
  return { ...actual, purchasesApi: { availability: vi.fn(), deletePurchase: vi.fn() } }
})

// Shampoo (product 9) appears on two lines: 4 + 3 = 7 to remove. Comb (product 12): 5, the store has plenty.
const purchase: PurchaseDetail = {
  id: 3, purchased_by: 1, supplier_name: 'Acme', invoice_number: null, purchase_date: '2026-11-25', total_amount: 0,
  items: [
    { id: 55, product_id: 9, product_name: 'Shampoo', quantity: 4, unit_cost: '1000.00', line_total: 4000 },
    { id: 56, product_id: 12, product_name: 'Comb', quantity: 5, unit_cost: '200.00', line_total: 1000 },
    { id: 57, product_id: 9, product_name: 'Shampoo', quantity: 3, unit_cost: '1000.00', line_total: 3000 },
  ],
}

const shampoo: Availability = {
  store: { location_id: 1, name: 'Main Store', stock: 4 },
  shops: [{ location_id: 2, name: 'Kariakoo', stock: 5 }],
  removable: 9, required: 7, needs_allocation: true,
}
const comb: Availability = {
  store: { location_id: 1, name: 'Main Store', stock: 50 }, shops: [], removable: 50, required: 5, needs_allocation: false,
}

function setup() {
  const onClose = vi.fn()
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <QueryClientProvider client={qc}>
      <DeletePurchaseDialog purchase={purchase} onClose={onClose} />
    </QueryClientProvider>,
  )
  return { onClose }
}

describe('DeletePurchaseDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(purchasesApi.availability).mockImplementation(((_p: number, itemId: number) =>
      Promise.resolve({ data: { data: itemId === 55 ? shampoo : comb } })) as never)
    vi.mocked(purchasesApi.deletePurchase).mockResolvedValue({ data: { message: 'ok' } } as never)
  })

  it('checks stock once per product, for the product total', async () => {
    setup()
    await screen.findByLabelText('Take from Kariakoo')
    expect(purchasesApi.availability).toHaveBeenCalledTimes(2)
    expect(purchasesApi.availability).toHaveBeenCalledWith(3, 55, 7)
    expect(purchasesApi.availability).toHaveBeenCalledWith(3, 56, 5)
    // Only the product that needs shops gets a take-back section.
    expect(screen.getByRole('heading', { name: 'Shampoo' })).toBeInTheDocument()
    expect(screen.queryByRole('heading', { name: 'Comb' })).not.toBeInTheDocument()
  })

  it('requires a reason', async () => {
    const user = userEvent.setup()
    setup()
    await user.type(await screen.findByLabelText('Take from Kariakoo'), '3')
    await user.click(screen.getByRole('button', { name: 'Delete purchase' }))
    expect(await screen.findByText('Reason is required')).toBeInTheDocument()
    expect(purchasesApi.deletePurchase).not.toHaveBeenCalled()
  })

  it('sends allocations keyed by product_id', async () => {
    const user = userEvent.setup()
    const { onClose } = setup()
    const del = screen.getByRole('button', { name: 'Delete purchase' })
    await user.type(await screen.findByLabelText('Take from Kariakoo'), '2')
    expect(del).toBeDisabled()
    await user.type(screen.getByLabelText('Take from Kariakoo'), '{backspace}3')
    expect(del).toBeEnabled()
    await user.type(screen.getByLabelText('Reason'), 'Entered twice')
    await user.click(del)
    await vi.waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(purchasesApi.deletePurchase).toHaveBeenCalledWith(3, {
      reason: 'Entered twice',
      allocations: { 9: [{ location_id: 2, quantity: 3 }] },
    })
  })

  it('blocks when stock has already been sold', async () => {
    vi.mocked(purchasesApi.availability).mockImplementation(((_p: number, itemId: number) =>
      Promise.resolve({ data: { data: itemId === 55 ? { ...shampoo, removable: 5 } : comb } })) as never)
    setup()
    expect(await screen.findByRole('alert')).toHaveTextContent('Only 5 can be removed — 2 have already been sold')
    expect(screen.getByRole('button', { name: 'Delete purchase' })).toBeDisabled()
  })
})
