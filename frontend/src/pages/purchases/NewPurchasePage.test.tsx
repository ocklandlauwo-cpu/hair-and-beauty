import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import NewPurchasePage from './NewPurchasePage'
import { purchasesApi } from '@/api/purchases'
import { makeEntitlements, signIn } from '@/test/entitlements'
import type { BusinessEntitlements, Role } from '@/types'

vi.mock('@/api/locations', () => ({
  locationsApi: {
    list: vi.fn(() => Promise.resolve({ data: { data: [
      { id: 1, name: 'Main Store', type: 'store', is_active: true },
      { id: 4, name: 'Kariakoo', type: 'shop', is_active: true },
      { id: 5, name: 'Mbezi', type: 'shop', is_active: true },
      { id: 6, name: 'Closed Shop', type: 'shop', is_active: false },
    ] } })),
  },
}))
vi.mock('@/api/products', () => ({
  productsApi: {
    list: vi.fn(() => Promise.resolve({ data: { data: [
      { id: 9, name: 'Shampoo', latest_cost: '500', category_name: 'Cosmetics' },
    ] } })),
  },
}))
vi.mock('@/api/purchases', () => ({
  purchasesApi: { create: vi.fn(() => Promise.resolve({ data: { data: {} } })) },
}))

function renderPage(role: Role, ent: BusinessEntitlements, locationId: number | null = null) {
  signIn(role, ent, { location_id: locationId })
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}><AuthProvider><MemoryRouter><NewPurchasePage /></MemoryRouter></AuthProvider></QueryClientProvider>,
  )
}

/** The "Receive into" option labels, once the option named `last` has loaded. */
async function optionNames(last: string) {
  const select = await screen.findByLabelText(/receive into/i)
  await within(select).findByRole('option', { name: last })
  return within(select).getAllByRole('option').map(o => o.textContent)
}

describe('NewPurchasePage "Receive into"', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('admin with distribution: the store (default) and every active shop', async () => {
    renderPage('admin', makeEntitlements())
    expect(await optionNames('Mbezi')).toEqual(['Main Store (central store)', 'Kariakoo', 'Mbezi'])
    expect(screen.getByLabelText(/receive into/i)).toHaveValue('1')
  })

  it('store keeper without distribution: shops only', async () => {
    renderPage('store_keeper', makeEntitlements({ modules: ['customers'] }))
    expect(await optionNames('Mbezi')).toEqual(['Kariakoo', 'Mbezi'])
  })

  it('store keeper not in direct_purchase_roles: the store only', async () => {
    renderPage('store_keeper', makeEntitlements({ direct_purchase_roles: ['admin'] }))
    expect(await optionNames('Main Store (central store)')).toEqual(['Main Store (central store)'])
  })

  it('seller in direct_purchase_roles: only their own shop, sent as location_id', async () => {
    renderPage('seller', makeEntitlements({ direct_purchase_roles: ['admin', 'seller'] }), 5)
    expect(await optionNames('Mbezi')).toEqual(['Mbezi'])

    const user = userEvent.setup()
    await user.type(screen.getByPlaceholderText(/search products/i), 'Sha')
    await user.click(await screen.findByRole('button', { name: /shampoo/i }))
    await user.click(screen.getByRole('button', { name: /record purchase/i }))
    await vi.waitFor(() => expect(purchasesApi.create).toHaveBeenCalledWith(expect.objectContaining({ location_id: 5 })))
  })

  it('hides the form for a role allowed neither into the store nor a shop', () => {
    renderPage('seller', makeEntitlements(), 5)
    expect(screen.queryByLabelText(/receive into/i)).toBeNull()
    expect(screen.queryByRole('button', { name: /record purchase/i })).toBeNull()
    expect(screen.getByText(/not allowed to record purchases/i)).toBeInTheDocument()
  })

  it('hides the expiry field without the expiry_tracking module', async () => {
    renderPage('admin', makeEntitlements({ modules: ['distribution'] }))
    const user = userEvent.setup()
    await user.type(screen.getByPlaceholderText(/search products/i), 'Sha')
    await user.click(await screen.findByRole('button', { name: /shampoo/i }))
    expect(screen.queryByLabelText(/expiry/i)).toBeNull()
  })

  it('tells an admin a shop purchase goes as a distribution the seller confirms', async () => {
    renderPage('admin', makeEntitlements())
    await optionNames('Mbezi')
    expect(screen.queryByText(/as a distribution/i)).toBeNull() // the store is the default

    const user = userEvent.setup()
    await user.selectOptions(screen.getByLabelText(/receive into/i), '4')
    expect(screen.getByText(/goes to Kariakoo as a distribution/i)).toBeInTheDocument()
  })

  it('gives no distribution note to a seller buying into their own shop, or without the module', async () => {
    renderPage('seller', makeEntitlements({ direct_purchase_roles: ['admin', 'seller'] }), 5)
    await optionNames('Mbezi')
    expect(screen.queryByText(/as a distribution/i)).toBeNull()
  })

  it('gives no distribution note without the distribution module', async () => {
    renderPage('store_keeper', makeEntitlements({ modules: ['customers'] }))
    await optionNames('Mbezi')
    expect(screen.queryByText(/as a distribution/i)).toBeNull()
  })

  it('shows the expiry field with expiry_tracking', async () => {
    renderPage('admin', makeEntitlements())
    const user = userEvent.setup()
    await user.type(screen.getByPlaceholderText(/search products/i), 'Sha')
    await user.click(await screen.findByRole('button', { name: /shampoo/i }))
    expect(screen.getByLabelText(/expiry/i)).toBeInTheDocument()
  })
})
