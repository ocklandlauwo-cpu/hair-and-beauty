import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { purchasesApi, type Purchase, type PurchaseDetail } from '@/api/purchases'
import { todayEat } from '@/components/purchases/corrections'
import PurchasesPage from './PurchasesPage'

vi.mock('@/api/purchases', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/api/purchases')>()
  return {
    ...actual,
    purchasesApi: { list: vi.fn(), show: vi.fn(), availability: vi.fn(), adjustments: vi.fn(), deletePurchase: vi.fn() },
  }
})

function daysAgo(n: number): string {
  const [y, m, d] = todayEat().split('-').map(Number)
  return new Date(Date.UTC(y, m - 1, d - n)).toISOString().slice(0, 10)
}

const recent: Purchase = { id: 3, purchased_by: 1, supplier_name: 'Acme', invoice_number: null, purchase_date: daysAgo(2), total_amount: 6000 }
const old: Purchase = { id: 2, purchased_by: 1, supplier_name: 'Oldco', invoice_number: null, purchase_date: daysAgo(45), total_amount: 1000 }
const deleted: Purchase = {
  id: 1, purchased_by: 1, supplier_name: 'Dupe Ltd', invoice_number: null, purchase_date: daysAgo(3), total_amount: 500,
  deleted_at: '2026-11-29T10:00:00Z', delete_reason: 'Entered twice',
}

const detail = (p: Purchase, items: PurchaseDetail['items']): PurchaseDetail => ({ ...p, items })
const shampoo = { id: 55, product_id: 9, product_name: 'Shampoo', quantity: 6, unit_cost: '1000.00', line_total: 6000 }

function setup(role: string) {
  localStorage.setItem('auth_user', JSON.stringify({ id: 1, name: 'Jane', email: 'j@x.test', role }))
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={qc}>
      <AuthProvider>
        <MemoryRouter><PurchasesPage /></MemoryRouter>
      </AuthProvider>
    </QueryClientProvider>,
  )
}

describe('PurchasesPage corrections', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
    vi.mocked(purchasesApi.list).mockImplementation(((_page: number, includeDeleted: boolean) =>
      Promise.resolve({ data: { data: includeDeleted ? [recent, old, deleted] : [recent, old] } })) as never)
    vi.mocked(purchasesApi.show).mockImplementation(((id: number) => {
      const p = [recent, old, deleted].find((x) => x.id === id)!
      return Promise.resolve({ data: { data: detail(p, [{ ...shampoo }]) } })
    }) as never)
    vi.mocked(purchasesApi.availability).mockResolvedValue({
      data: { data: { store: { location_id: 1, name: 'Main Store', stock: 10 }, shops: [], removable: 10, required: 6, needs_allocation: false } },
    } as never)
    vi.mocked(purchasesApi.adjustments).mockResolvedValue({ data: { data: [] } } as never)
  })

  it('shows correction actions to admins on a recent purchase', async () => {
    const user = userEvent.setup()
    setup('admin')
    await user.click(await screen.findByText('Acme'))
    expect(await screen.findByRole('button', { name: 'Edit Shampoo' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Delete Shampoo' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Add line' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Delete purchase' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Corrections/ })).toBeInTheDocument()
  })

  it('hides the actions for a purchase older than 30 days', async () => {
    const user = userEvent.setup()
    setup('admin')
    await user.click(await screen.findByText('Oldco'))
    expect(await screen.findByText('Shampoo')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Edit Shampoo' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Add line' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Delete purchase' })).not.toBeInTheDocument()
  })

  it('hides the actions and the deleted toggle from non-admins', async () => {
    const user = userEvent.setup()
    setup('store_keeper')
    await user.click(await screen.findByText('Acme'))
    expect(await screen.findByText('Shampoo')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Edit Shampoo' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Delete purchase' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Corrections/ })).not.toBeInTheDocument()
    expect(screen.queryByLabelText('Show deleted')).not.toBeInTheDocument()
  })

  it('shows deleted purchases greyed out and read-only with their reason', async () => {
    const user = userEvent.setup()
    setup('admin')
    await screen.findByText('Acme')
    expect(screen.queryByText('Dupe Ltd')).not.toBeInTheDocument()

    await user.click(screen.getByLabelText('Show deleted'))
    expect(purchasesApi.list).toHaveBeenLastCalledWith(1, true)
    const row = (await screen.findByText('Dupe Ltd')).closest('tr')!
    expect(row).toHaveTextContent('Deleted')
    expect(row).toHaveTextContent('Entered twice')

    await user.click(row)
    expect(await screen.findAllByText('Shampoo')).not.toHaveLength(0)
    expect(screen.queryByRole('button', { name: 'Edit Shampoo' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Delete purchase' })).not.toBeInTheDocument()
  })

  it('sends the admin to Delete purchase when deleting the only line', async () => {
    const user = userEvent.setup()
    setup('admin')
    await user.click(await screen.findByText('Acme'))
    await user.click(await screen.findByRole('button', { name: 'Delete Shampoo' }))
    const notice = screen.getByRole('dialog', { name: 'Delete line — Shampoo' })
    expect(notice).toHaveTextContent('This is the only line — delete the whole purchase instead')
    await user.click(within(notice).getByRole('button', { name: 'Delete purchase' }))
    expect(screen.getByRole('dialog', { name: 'Delete purchase #3' })).toBeInTheDocument()
    expect(screen.queryByRole('dialog', { name: 'Delete line — Shampoo' })).not.toBeInTheDocument()
  })
})
