import { describe, it, expect, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import Sidebar from './Sidebar'
import { makeEntitlements, signIn, starterEntitlements } from '@/test/entitlements'
import type { BusinessEntitlements, Role } from '@/types'

function renderSidebar(role: Role, ent?: BusinessEntitlements, permissions?: string[]) {
  signIn(role, ent, { permissions })
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <AuthProvider>
        <MemoryRouter>
          <Sidebar isOpen onClose={() => {}} />
        </MemoryRouter>
      </AuthProvider>
    </QueryClientProvider>,
  )
}

async function openAll() {
  const user = userEvent.setup()
  for (const label of ['Product Cycle', 'Settings', 'Report', 'AI - Report']) {
    const btn = screen.queryByRole('button', { name: label })
    if (btn) await user.click(btn)
  }
}

describe('Sidebar entitlements', () => {
  beforeEach(() => localStorage.clear())

  it('shows every item normally for a Professional business with all modules', async () => {
    renderSidebar('admin', makeEntitlements())
    await openAll()
    for (const name of ['Saloon Center', 'Distributions', 'Clients', 'Attendance', 'Graphical View', 'Slow Products', 'Top Client Spend']) {
      const link = screen.getByRole('link', { name })
      expect(within(link).queryByTestId('nav-lock')).toBeNull()
    }
    expect(screen.getByRole('link', { name: 'Business Settings' })).toBeInTheDocument()
  })

  it('no longer shows Reconciliation to any role', async () => {
    for (const role of ['admin', 'store_keeper', 'seller'] as Role[]) {
      const { unmount } = renderSidebar(role, makeEntitlements())
      await openAll()
      expect(screen.queryByRole('link', { name: 'Reconciliation' })).toBeNull()
      unmount()
      localStorage.clear()
    }
  })

  it('hides items whose module is off', async () => {
    renderSidebar('admin', starterEntitlements())
    await openAll()
    for (const name of ['Saloon Center', 'Distributions', 'Clients', 'Send SMS', 'Attendance', 'Saloon Services', 'Saloon Tools', 'Top Client Spend']) {
      expect(screen.queryByRole('link', { name })).toBeNull()
    }
  })

  it('shows locked features with a lock and the upgrade tooltip', async () => {
    renderSidebar('admin', starterEntitlements({ modules: ['attendance'] }))
    await openAll()
    const graphical = screen.getByRole('link', { name: 'Graphical View' })
    expect(within(graphical).getByTestId('nav-lock')).toBeInTheDocument()
    expect(graphical).toHaveAttribute('title', 'Available on Professional plan — contact Biashara Kidigit')
    const attendance = screen.getByRole('link', { name: 'Attendance' })
    expect(attendance).toHaveAttribute('title', 'Available on Business plan — contact Biashara Kidigit')
  })

  it('shows Purchases to a seller only when sellers may receive into their shop', () => {
    renderSidebar('seller', makeEntitlements())
    expect(screen.queryByRole('link', { name: 'Purchases' })).toBeNull()
  })

  it('shows Purchases to a seller allowed by direct_purchase_roles', () => {
    renderSidebar('seller', makeEntitlements({ direct_purchase_roles: ['admin', 'seller'] }))
    expect(screen.getByRole('link', { name: 'Purchases' })).toHaveAttribute('href', '/purchases/new')
  })

  it('hides Purchases from a store keeper allowed neither into the store nor a shop', () => {
    renderSidebar('store_keeper', makeEntitlements({ modules: [], direct_purchase_roles: ['admin'] }))
    expect(screen.queryByRole('link', { name: 'Purchases' })).toBeNull()
  })

  it('lists Bank Transactions right after Subscription for an admin with bank access', async () => {
    renderSidebar('admin', makeEntitlements())
    const labels = screen.getAllByRole('link').map(l => l.textContent?.trim())
    const sub = labels.indexOf('Subscription')
    expect(sub).toBeGreaterThan(-1)
    expect(labels[sub + 1]).toBe('Bank Transactions')
    expect(screen.getByRole('link', { name: 'Bank Transactions' })).toHaveAttribute('href', '/bank')
  })

  it('hides Bank Transactions without bank.manage', async () => {
    renderSidebar('admin', makeEntitlements(), ['purchases.view'])
    expect(screen.queryByRole('link', { name: 'Bank Transactions' })).toBeNull()
  })

  it('hides items the user has no permission for (can() gating)', async () => {
    // An admin-based custom role without users.manage, roles.manage, settings.manage or reports.sales.
    renderSidebar('admin', makeEntitlements(), ['purchases.view', 'categories.manage', 'reports.pnl'])
    await openAll()
    for (const name of ['Users', 'Roles', 'Business Settings', 'Subscription', 'Sales Report', 'Providers', 'Slow Products']) {
      expect(screen.queryByRole('link', { name })).toBeNull()
    }
    for (const name of ['Purchases', 'Categories', 'P&L Report']) {
      expect(screen.getByRole('link', { name })).toBeInTheDocument()
    }
  })

  it('shows Send SMS only with sms.send and the Customers module', async () => {
    renderSidebar('admin', makeEntitlements(), ['sms.send'])
    await openAll()
    expect(screen.getByRole('link', { name: 'Send SMS' })).toHaveAttribute('href', '/sms')
  })

  it('hides Send SMS without sms.send', async () => {
    renderSidebar('admin', makeEntitlements(), ['clients.manage'])
    await openAll()
    expect(screen.queryByRole('link', { name: 'Send SMS' })).toBeNull()
  })

  it('shows Roles to the built-in Administrator', async () => {
    renderSidebar('admin', makeEntitlements())
    await openAll()
    expect(screen.getByRole('link', { name: 'Roles' })).toHaveAttribute('href', '/roles')
  })

  it('shows the business display name and logo instead of a fixed brand', () => {
    localStorage.setItem('auth_token', 't')
    localStorage.setItem('auth_user', JSON.stringify({
      id: 1, name: 'U', email: 'u@x', role: 'seller', location_id: 2, is_active: true,
      business: { id: 3, name: 'Zuri Ltd', display_name: 'Zuri Salon', logo_url: 'http://x/storage/logos/3-a.png', entitlements: makeEntitlements() },
      created_at: '', updated_at: '',
    }))
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    const { container } = render(
      <QueryClientProvider client={qc}><AuthProvider><MemoryRouter><Sidebar isOpen onClose={() => {}} /></MemoryRouter></AuthProvider></QueryClientProvider>,
    )
    expect(screen.getByTestId('sidebar-brand')).toHaveTextContent('Zuri Salon')
    expect(screen.queryByText(/Hair & Beauty/)).toBeNull()
    expect(container.querySelector('img')).toHaveAttribute('src', 'http://x/storage/logos/3-a.png')
  })
})
