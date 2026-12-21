import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { suppliersApi, type Supplier } from '@/api/suppliers'
import { purchasesApi } from '@/api/purchases'
import { makeEntitlements, signIn } from '@/test/entitlements'
import SuppliersPage from './SuppliersPage'
import NewPurchasePage from './purchases/NewPurchasePage'
import Sidebar from '@/components/layout/Sidebar'

vi.mock('@/api/suppliers', () => ({
  suppliersApi: { list: vi.fn(), create: vi.fn(), update: vi.fn(), delete: vi.fn() },
}))
vi.mock('@/api/purchases', () => ({ purchasesApi: { create: vi.fn(() => Promise.resolve({ data: { data: {} } })) } }))
vi.mock('@/api/products', () => ({
  productsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 9, name: 'Shampoo', latest_cost: '500', category_name: 'Cosmetics' }] } })) },
}))
vi.mock('@/api/locations', () => ({
  locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 1, name: 'Main Store', type: 'store', is_active: true }] } })) },
}))

const mzizima: Supplier = { id: 3, name: 'Mzizima Stationers', contact_phone: '0713 000 111', location: 'Kariakoo', is_active: true, purchases_count: 2 }

function wrap(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(suppliersApi.list).mockResolvedValue({ data: { data: [mzizima] } } as never)
  vi.mocked(suppliersApi.create).mockResolvedValue({ data: { data: mzizima } } as never)
  vi.mocked(suppliersApi.update).mockResolvedValue({ data: { data: mzizima } } as never)
  signIn('admin', makeEntitlements())
})

describe('Suppliers page', () => {
  it('lists suppliers and adds one with name, contact and location', async () => {
    wrap(<SuppliersPage />)
    const user = userEvent.setup()
    expect(await screen.findByText('Mzizima Stationers')).toBeInTheDocument()
    expect(screen.getByText('0713 000 111')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: /add supplier/i }))
    const dialog = screen.getByRole('dialog', { name: 'Add supplier' })
    await user.click(within(dialog).getByRole('button', { name: 'Add supplier' }))
    expect(within(dialog).getByRole('alert')).toHaveTextContent('Enter the supplier name')
    await user.type(within(dialog).getByLabelText('Name of supplier'), 'Kariakoo Paper')
    await user.type(within(dialog).getByLabelText(/contact no/i), '0754 123 456')
    await user.type(within(dialog).getByLabelText(/location/i), 'Kariakoo')
    await user.click(within(dialog).getByRole('button', { name: 'Add supplier' }))
    await waitFor(() => expect(suppliersApi.create).toHaveBeenCalledWith({
      name: 'Kariakoo Paper', contact_phone: '0754 123 456', location: 'Kariakoo', is_active: true,
    }))
  })

  it('edits a supplier and shows why a used supplier cannot be deleted', async () => {
    vi.mocked(suppliersApi.delete).mockRejectedValue({ response: { status: 422, data: { message: 'Mzizima Stationers is on 2 purchase(s), so it cannot be deleted. Deactivate it instead.' } } })
    wrap(<SuppliersPage />)
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Edit Mzizima Stationers' }))
    const dialog = screen.getByRole('dialog', { name: 'Edit supplier' })
    await user.click(within(dialog).getByLabelText(/active/i))
    await user.click(within(dialog).getByRole('button', { name: 'Save changes' }))
    await waitFor(() => expect(suppliersApi.update).toHaveBeenCalledWith(3, expect.objectContaining({ is_active: false })))

    await user.click(screen.getByRole('button', { name: 'Delete Mzizima Stationers' }))
    await user.click(screen.getByRole('button', { name: 'Confirm' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Deactivate it instead')
  })
})

describe('Supplier on the purchase form', () => {
  const addItemAndSubmit = async (user: ReturnType<typeof userEvent.setup>) => {
    await user.type(screen.getByPlaceholderText(/search products/i), 'Sha')
    await user.click(await screen.findByRole('button', { name: /shampoo/i }))
    await user.click(screen.getByRole('button', { name: /record purchase/i }))
  }

  it('sends the chosen supplier', async () => {
    wrap(<NewPurchasePage />)
    const user = userEvent.setup()
    const select = await screen.findByLabelText('Supplier')
    await within(select).findByRole('option', { name: 'Mzizima Stationers (Kariakoo)' })
    await user.selectOptions(select, '3')
    await addItemAndSubmit(user)
    await waitFor(() => expect(purchasesApi.create).toHaveBeenCalledWith(expect.objectContaining({ supplier_id: 3, supplier_name: undefined })))
    expect(suppliersApi.list).toHaveBeenCalledWith(true)
  })

  it('takes a typed name under Other', async () => {
    wrap(<NewPurchasePage />)
    const user = userEvent.setup()
    await user.selectOptions(await screen.findByLabelText('Supplier'), 'other')
    await user.type(screen.getByLabelText('Supplier name'), 'Street vendor')
    await addItemAndSubmit(user)
    await waitFor(() => expect(purchasesApi.create).toHaveBeenCalledWith(expect.objectContaining({ supplier_id: undefined, supplier_name: 'Street vendor' })))
  })
})

describe('Suppliers menu link', () => {
  it('is under Settings for an admin', async () => {
    wrap(<Sidebar isOpen onClose={() => {}} />)
    await userEvent.setup().click(screen.getByRole('button', { name: 'Settings' }))
    expect(screen.getByRole('link', { name: 'Suppliers' })).toHaveAttribute('href', '/suppliers')
  })

  it('is hidden without suppliers.manage', async () => {
    signIn('admin', makeEntitlements(), { permissions: ['settings.manage', 'purchases.view'] })
    wrap(<Sidebar isOpen onClose={() => {}} />)
    await userEvent.setup().click(screen.getByRole('button', { name: 'Settings' }))
    expect(screen.queryByRole('link', { name: 'Suppliers' })).toBeNull()
  })
})
