import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { purchasesApi, type Availability } from '@/api/purchases'
import EditPurchaseLineDialog from './EditPurchaseLineDialog'

vi.mock('@/api/purchases', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/purchases')>()
  return { ...actual, purchasesApi: { availability: vi.fn(), updateItem: vi.fn() } }
})

const item = { id: 55, product_id: 9, product_name: 'Shampoo', quantity: 10, unit_cost: '1000.00', line_total: 10000 }

const availability: Availability = {
  store: { location_id: 1, name: 'Main Store', stock: 5 },
  shops: [{ location_id: 2, name: 'Kariakoo', stock: 6 }],
  removable: 11,
  required: 8,
  needs_allocation: true,
}

const staleError = Object.assign(new Error('422'), {
  isAxiosError: true,
  response: { status: 422, data: { code: 'allocation_mismatch', message: 'An allocation is more than the shop has in stock.' } },
})

function setup(line: typeof item | (Omit<typeof item, 'quantity'> & { quantity: string; measure?: 'kg' }) = item) {
  const onClose = vi.fn()
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })
  render(
    <QueryClientProvider client={qc}>
      <EditPurchaseLineDialog purchaseId={3} item={line} onClose={onClose} />
    </QueryClientProvider>,
  )
  return { onClose }
}

describe('EditPurchaseLineDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(purchasesApi.updateItem).mockResolvedValue({ data: { data: {} } } as never)
    vi.mocked(purchasesApi.availability).mockResolvedValue({ data: { data: availability } } as never)
  })

  it('requires a reason', async () => {
    const user = userEvent.setup()
    setup()
    await user.clear(screen.getByLabelText('Unit cost (TZS)'))
    await user.type(screen.getByLabelText('Unit cost (TZS)'), '1200')
    await user.click(screen.getByRole('button', { name: 'Save' }))
    expect(await screen.findByText('Reason is required')).toBeInTheDocument()
    expect(purchasesApi.updateItem).not.toHaveBeenCalled()
  })

  it('saves a cost change without asking for stock', async () => {
    const user = userEvent.setup()
    const { onClose } = setup()
    await user.clear(screen.getByLabelText('Unit cost (TZS)'))
    await user.type(screen.getByLabelText('Unit cost (TZS)'), '1200')
    await user.type(screen.getByLabelText('Reason'), 'Typo in cost')
    await user.click(screen.getByRole('button', { name: 'Save' }))
    await vi.waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(purchasesApi.availability).not.toHaveBeenCalled()
    expect(purchasesApi.updateItem).toHaveBeenCalledWith(3, 55, { unit_cost: 1200, reason: 'Typo in cost' })
  })

  it('asks which shops give stock back when the store is not enough', async () => {
    const user = userEvent.setup()
    const { onClose } = setup()
    await user.clear(screen.getByLabelText('Quantity'))
    await user.type(screen.getByLabelText('Quantity'), '2')
    await user.type(screen.getByLabelText('Reason'), 'Entered 10 instead of 2')
    await user.click(screen.getByRole('button', { name: 'Save' }))

    expect(purchasesApi.availability).toHaveBeenCalledWith(3, 55, 8)
    const confirm = await screen.findByRole('button', { name: 'Confirm' })
    expect(confirm).toBeDisabled()
    await user.type(screen.getByLabelText('Take from Kariakoo'), '3')
    expect(confirm).toBeEnabled()
    await user.click(confirm)

    await vi.waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(purchasesApi.updateItem).toHaveBeenCalledWith(3, 55, {
      quantity: 2,
      reason: 'Entered 10 instead of 2',
      allocations: [{ location_id: 2, quantity: 3 }],
    })
  })

  it('refetches the stock when the server says it has changed', async () => {
    vi.mocked(purchasesApi.updateItem).mockRejectedValueOnce(staleError)
    const user = userEvent.setup()
    setup()
    await user.clear(screen.getByLabelText('Quantity'))
    await user.type(screen.getByLabelText('Quantity'), '2')
    await user.type(screen.getByLabelText('Reason'), 'Entered 10 instead of 2')
    await user.click(screen.getByRole('button', { name: 'Save' }))
    await user.type(await screen.findByLabelText('Take from Kariakoo'), '3')
    await user.click(screen.getByRole('button', { name: 'Confirm' }))

    expect(await screen.findByText('An allocation is more than the shop has in stock.')).toBeInTheDocument()
    await vi.waitFor(() => expect(purchasesApi.availability).toHaveBeenCalledTimes(2))
    await vi.waitFor(() => expect(screen.getByLabelText('Take from Kariakoo')).toHaveValue(null))
  })

  it('saves a reduction straight away when the store holds enough', async () => {
    vi.mocked(purchasesApi.availability).mockResolvedValue({
      data: { data: { ...availability, store: { ...availability.store, stock: 20 }, required: 1, needs_allocation: false } },
    } as never)
    const user = userEvent.setup()
    const { onClose } = setup()
    await user.clear(screen.getByLabelText('Quantity'))
    await user.type(screen.getByLabelText('Quantity'), '9')
    await user.type(screen.getByLabelText('Reason'), 'One too many')
    await user.click(screen.getByRole('button', { name: 'Save' }))
    await vi.waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(purchasesApi.updateItem).toHaveBeenCalledWith(3, 55, { quantity: 9, reason: 'One too many' })
  })

  // The API returns quantities as numeric strings ("3.000").
  const stringItem = { ...item, quantity: '3.000' }

  it('does not send the quantity on a cost-only edit of a line whose quantity is "3.000"', async () => {
    const user = userEvent.setup()
    const { onClose } = setup(stringItem)
    await user.clear(screen.getByLabelText('Unit cost (TZS)'))
    await user.type(screen.getByLabelText('Unit cost (TZS)'), '1200')
    await user.type(screen.getByLabelText('Reason'), 'Typo in cost')
    await user.click(screen.getByRole('button', { name: 'Save' }))
    await vi.waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(purchasesApi.updateItem).toHaveBeenCalledWith(3, 55, { unit_cost: 1200, reason: 'Typo in cost' })
  })

  it('refuses a no-op edit of a line whose quantity is "3.000"', async () => {
    const user = userEvent.setup()
    setup(stringItem)
    await user.clear(screen.getByLabelText('Quantity'))
    await user.type(screen.getByLabelText('Quantity'), '3')
    await user.type(screen.getByLabelText('Reason'), 'Nothing really')
    await user.click(screen.getByRole('button', { name: 'Save' }))
    expect(await screen.findByText('Change the quantity or the unit cost.')).toBeInTheDocument()
    expect(purchasesApi.updateItem).not.toHaveBeenCalled()
  })

  it('lowers a kg line from 10 to 7.5, checking 2.5 kg of stock', async () => {
    vi.mocked(purchasesApi.availability).mockResolvedValue({ data: { data: {
      store: { location_id: 1, name: 'Main Store', stock: '10.000' }, shops: [], removable: '10.000', required: '2.500', needs_allocation: false,
    } } } as never)
    const user = userEvent.setup()
    const { onClose } = setup({ ...item, product_name: 'Rice', quantity: '10.000', measure: 'kg' })
    expect(screen.getByLabelText('Quantity')).toHaveValue(10)
    await user.clear(screen.getByLabelText('Quantity'))
    await user.type(screen.getByLabelText('Quantity'), '7.5')
    await user.type(screen.getByLabelText('Reason'), 'Miscount')
    await user.click(screen.getByRole('button', { name: 'Save' }))
    await vi.waitFor(() => expect(onClose).toHaveBeenCalled())
    expect(purchasesApi.availability).toHaveBeenCalledWith(3, 55, 2.5)
    expect(purchasesApi.updateItem).toHaveBeenCalledWith(3, 55, { quantity: 7.5, reason: 'Miscount' })
  })

  it('refuses a fractional quantity on a piece line', async () => {
    const user = userEvent.setup()
    setup()
    await user.clear(screen.getByLabelText('Quantity'))
    await user.type(screen.getByLabelText('Quantity'), '7.5')
    await user.type(screen.getByLabelText('Reason'), 'Miscount')
    await user.click(screen.getByRole('button', { name: 'Save' }))
    expect(await screen.findByText('Quantity must be a whole number of at least 1')).toBeInTheDocument()
    expect(purchasesApi.availability).not.toHaveBeenCalled()
  })
})
