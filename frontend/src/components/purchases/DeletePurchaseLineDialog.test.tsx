import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { purchasesApi, type Availability } from '@/api/purchases'
import DeletePurchaseLineDialog from './DeletePurchaseLineDialog'

vi.mock('@/api/purchases', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/purchases')>()
  return { ...actual, purchasesApi: { availability: vi.fn(), deleteItem: vi.fn() } }
})

const item = { id: 55, product_id: 9, product_name: 'Shampoo', quantity: 6, unit_cost: '1000.00', line_total: 6000 }

const availability: Availability = {
  store: { location_id: 1, name: 'Main Store', stock: 2 },
  shops: [{ location_id: 2, name: 'Kariakoo', stock: 6 }],
  removable: 8,
  required: 6,
  needs_allocation: true,
}

const staleError = Object.assign(new Error('422'), {
  isAxiosError: true,
  response: { status: 422, data: { code: 'allocation_mismatch', message: 'An allocation is more than the shop has in stock.' } },
})

function setup(isLastLine = false) {
  const onClose = vi.fn()
  const onDeletePurchase = vi.fn()
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <QueryClientProvider client={qc}>
      <DeletePurchaseLineDialog purchaseId={3} item={item} isLastLine={isLastLine} onClose={onClose} onDeletePurchase={onDeletePurchase} />
    </QueryClientProvider>,
  )
  return { onClose, onDeletePurchase }
}

describe('DeletePurchaseLineDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(purchasesApi.availability).mockResolvedValue({ data: { data: availability } } as never)
    vi.mocked(purchasesApi.deleteItem).mockResolvedValue({ data: { message: 'ok' } } as never)
  })

  it('requires a reason', async () => {
    vi.mocked(purchasesApi.availability).mockResolvedValue({
      data: { data: { ...availability, store: { ...availability.store, stock: 10 }, needs_allocation: false } },
    } as never)
    const user = userEvent.setup()
    setup()
    const del = await screen.findByRole('button', { name: 'Delete line' })
    await vi.waitFor(() => expect(del).toBeEnabled())
    await user.click(del)
    expect(await screen.findByText('Reason is required')).toBeInTheDocument()
    expect(purchasesApi.deleteItem).not.toHaveBeenCalled()
  })

  it('takes stock back from the chosen shops', async () => {
    const user = userEvent.setup()
    const { onClose } = setup()
    expect(purchasesApi.availability).toHaveBeenCalledWith(3, 55, 6)
    await user.type(screen.getByLabelText('Reason'), 'Entered twice')
    const shop = await screen.findByLabelText('Take from Kariakoo')
    const del = screen.getByRole('button', { name: 'Delete line' })
    expect(del).toBeDisabled()
    await user.type(shop, '4')
    expect(del).toBeEnabled()
    await user.click(del)
    await vi.waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(purchasesApi.deleteItem).toHaveBeenCalledWith(3, 55, {
      reason: 'Entered twice',
      allocations: [{ location_id: 2, quantity: 4 }],
    })
  })

  it('refetches the stock when the server says it has changed', async () => {
    vi.mocked(purchasesApi.deleteItem).mockRejectedValueOnce(staleError)
    const user = userEvent.setup()
    setup()
    await user.type(screen.getByLabelText('Reason'), 'Entered twice')
    await user.type(await screen.findByLabelText('Take from Kariakoo'), '4')
    await user.click(screen.getByRole('button', { name: 'Delete line' }))
    expect(await screen.findByText('An allocation is more than the shop has in stock.')).toBeInTheDocument()
    await vi.waitFor(() => expect(purchasesApi.availability).toHaveBeenCalledTimes(2))
  })

  it('points to Delete purchase for the only line of a purchase', async () => {
    const user = userEvent.setup()
    const { onDeletePurchase } = setup(true)
    expect(screen.getByText('This is the only line — delete the whole purchase instead')).toBeInTheDocument()
    expect(purchasesApi.availability).not.toHaveBeenCalled()
    await user.click(screen.getByRole('button', { name: 'Delete purchase' }))
    expect(onDeletePurchase).toHaveBeenCalled()
  })
})
