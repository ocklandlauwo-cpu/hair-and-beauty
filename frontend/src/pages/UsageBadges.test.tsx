import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { ReactNode } from 'react'
import { AuthProvider } from '@/contexts/AuthContext'
import UsersPage from './UsersPage'
import SubscriptionPage from './SubscriptionPage'
import ProductsPage from './ProductsPage'
import { makeEntitlements, signIn } from '@/test/entitlements'

vi.mock('@/api/users', () => ({
  usersApi: { list: vi.fn(() => Promise.resolve({ data: { data: [], meta: { current_page: 1, last_page: 1, per_page: 50, total: 0 } } })) },
}))
vi.mock('@/api/roles', () => ({ rolesApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))
vi.mock('@/api/locations', () => ({
  locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })), create: vi.fn() },
}))
vi.mock('@/api/products', () => ({
  productsApi: { list: vi.fn(() => new Promise(() => {})) },
}))
vi.mock('@/api/business', () => ({
  businessApi: {
    subscription: vi.fn(() => Promise.resolve({ data: {
      plan: { code: 'business', name: 'Business', max_shops: 3, max_users: 10, max_products: 2000, sms_per_month: 40 },
      access: { status: 'active', ends_at: '2027-11-25', grace_ends_at: '2027-12-02', days_left: 300 },
      entries: [],
    } })),
  },
}))

function wrap(ui: ReactNode) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>,
  )
}

const LIMITS_FULL = makeEntitlements({
  limits: { users: { max: 10, used: 10 }, shops: { max: 3, used: 3 }, products: { max: 2000, used: 2000 } },
})
const LIMITS_ROOM = makeEntitlements({
  limits: { users: { max: 10, used: 7 }, shops: { max: 3, used: 2 }, products: { max: 2000, used: 1240 } },
})

describe('usage badges', () => {
  beforeEach(() => localStorage.clear())

  it('Users page shows "Users: 7 of 10" with Add User enabled', () => {
    signIn('admin', LIMITS_ROOM)
    wrap(<UsersPage />)
    expect(screen.getByTestId('usage-users')).toHaveTextContent('Users: 7 of 10')
    expect(screen.getByRole('button', { name: /add user/i })).toBeEnabled()
  })

  it('Users page disables Add User when full, with the limit message', () => {
    signIn('admin', LIMITS_FULL)
    wrap(<UsersPage />)
    expect(screen.getByRole('button', { name: /add user/i })).toBeDisabled()
    expect(screen.getByText('Your plan allows 10 users. Contact Biashara Kidigit to add more.')).toBeInTheDocument()
  })

  it('Subscription page Shops shows "Shops: 2 of 3" and disables Add shop when full', async () => {
    signIn('admin', LIMITS_ROOM)
    const { unmount } = wrap(<SubscriptionPage />)
    expect(await screen.findByTestId('usage-shops')).toHaveTextContent('Shops: 2 of 3')
    expect(screen.getByRole('button', { name: /add shop/i })).toBeEnabled()
    unmount()

    signIn('admin', LIMITS_FULL)
    wrap(<SubscriptionPage />)
    expect(await screen.findByRole('button', { name: /add shop/i })).toBeDisabled()
  })

  it('Products page shows "Products: 1,240 of 2,000" or unlimited, and disables New Product when full', () => {
    signIn('admin', LIMITS_ROOM)
    const { unmount } = wrap(<ProductsPage />)
    expect(screen.getByTestId('usage-products')).toHaveTextContent('Products: 1,240 of 2,000')
    expect(screen.getByRole('link', { name: /new product/i })).toBeInTheDocument()
    unmount()

    signIn('admin', makeEntitlements())
    const second = wrap(<ProductsPage />)
    expect(screen.getByTestId('usage-products')).toHaveTextContent('Products: 1,240 (unlimited)')
    second.unmount()

    signIn('admin', LIMITS_FULL)
    wrap(<ProductsPage />)
    expect(screen.queryByRole('link', { name: /new product/i })).toBeNull()
    expect(screen.getByRole('button', { name: /new product/i })).toBeDisabled()
  })
})

describe('Products page Asked Products tab', () => {
  beforeEach(() => localStorage.clear())

  it('shows the upgrade text instead of the list when asked_products is locked', async () => {
    signIn('admin', makeEntitlements({ features: [], locked: { asked_products: 'Professional' } }))
    wrap(<ProductsPage />)
    await userEvent.setup().click(screen.getByRole('button', { name: /asked products/i }))
    expect(screen.getByTestId('upgrade-message')).toHaveTextContent('Available on Professional plan — contact Biashara Kidigit')
  })
})
