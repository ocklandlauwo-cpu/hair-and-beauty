import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { purchasesApi, type PurchaseAdjustment } from '@/api/purchases'
import { locationsApi } from '@/api/locations'
import PurchaseCorrectionsHistory from './PurchaseCorrectionsHistory'

vi.mock('@/api/purchases', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/purchases')>()
  return { ...actual, purchasesApi: { adjustments: vi.fn() } }
})
vi.mock('@/api/locations', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/locations')>()
  return { ...actual, locationsApi: { list: vi.fn() } }
})

const base = { performed_by: 4, performed_by_name: 'Jane Admin', created_at: '2026-11-28T09:15:00+03:00' }

const rows: PurchaseAdjustment[] = [
  {
    ...base, id: 1, purchase_item_id: 55, product_id: 9, action: 'edit_line',
    old: { quantity: '10.000', unit_cost: '1000.00' }, new: { quantity: '2.000', unit_cost: '1000.00' },
    allocations: { store: { location_id: 1, quantity: 5 }, shops: [{ location_id: 2, quantity: '3.000' }] },
    reason: 'Entered 10 instead of 2',
  },
  {
    ...base, id: 2, purchase_item_id: 60, product_id: 12, action: 'add_line',
    old: null, new: { id: 60, product_id: 12, batch_id: null, quantity: '4.000', unit_cost: '200.00' },
    allocations: null, reason: 'Forgot the combs',
  },
  {
    // A line whose product is on no remaining line: only the server's products map can name it.
    ...base, id: 4, purchase_item_id: 61, product_id: 20, action: 'delete_line',
    old: { id: 61, product_id: 20, batch_id: null, quantity: '1.500', unit_cost: '5000.00' }, new: null,
    allocations: { store: { location_id: 1, quantity: 1 }, shops: [] }, reason: 'Wrong product',
  },
  {
    ...base, id: 3, purchase_item_id: null, product_id: null, action: 'delete_purchase',
    old: { items: [{ id: 55, product_id: 9, quantity: 2, unit_cost: '1000.00' }] }, new: null,
    allocations: { 9: { store: { location_id: 1, quantity: 0 }, shops: [{ location_id: 3, quantity: 2 }] } },
    reason: 'Duplicate purchase',
  },
]

const items = [
  { id: 55, product_id: 9, product_name: 'Shampoo', quantity: 2, unit_cost: '1000.00', line_total: 2000 },
  { id: 60, product_id: 12, product_name: 'Comb', quantity: 4, unit_cost: '200.00', line_total: 800 },
]

describe('PurchaseCorrectionsHistory', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(purchasesApi.adjustments).mockResolvedValue({
      data: { data: rows, products: { 9: 'Shampoo', 12: 'Comb', 20: 'Hair Oil' }, measures: { 9: 'piece', 12: 'piece', 20: 'litre' } },
    } as never)
    vi.mocked(locationsApi.list).mockResolvedValue({
      data: { data: [
        { id: 1, name: 'Main Store', type: 'store' },
        { id: 2, name: 'Kariakoo', type: 'shop' },
        { id: 3, name: 'Sinza', type: 'shop' },
      ] },
    } as never)
  })

  it('loads and renders the corrections when expanded', async () => {
    const user = userEvent.setup()
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<QueryClientProvider client={qc}><PurchaseCorrectionsHistory purchaseId={3} items={items} /></QueryClientProvider>)

    expect(purchasesApi.adjustments).not.toHaveBeenCalled()
    await user.click(screen.getByRole('button', { name: /Corrections/ }))
    expect(purchasesApi.adjustments).toHaveBeenCalledWith(3)

    const table = await screen.findByRole('table')
    const [, edit, add, delLine, del] = within(table).getAllByRole('row')
    expect(edit).toHaveTextContent('Jane Admin')
    expect(edit).toHaveTextContent('Edited line')
    expect(edit).toHaveTextContent('Shampoo: qty 10 → 2')
    expect(edit).toHaveTextContent('Entered 10 instead of 2')
    expect(edit).toHaveTextContent('Kariakoo 3')
    expect(add).toHaveTextContent('Added line')
    expect(add).toHaveTextContent('Comb: 4 × 200')
    expect(delLine).toHaveTextContent('Deleted line')
    expect(delLine).toHaveTextContent('Hair Oil: 1.5 L × 5,000')
    expect(delLine).not.toHaveTextContent('Product #')
    expect(del).toHaveTextContent('Deleted purchase')
    expect(del).toHaveTextContent('Duplicate purchase')
    expect(del).toHaveTextContent('Shampoo: Sinza 2')
  })
})
