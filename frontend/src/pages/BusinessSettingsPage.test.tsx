import { describe, it, expect, vi, beforeEach } from 'vitest'
import { act, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import BusinessSettingsPage from './BusinessSettingsPage'
import { businessApi } from '@/api/business'
import { makeEntitlements, signIn } from '@/test/entitlements'
import type { DirectPurchaseRole } from '@/types'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })), create: vi.fn(), update: vi.fn() },
}))
vi.mock('@/api/business', async (orig) => ({
  ...(await orig<typeof import('@/api/business')>()),
  businessApi: {
    updateSettings: vi.fn((data: { direct_purchase_roles: string[] }) => Promise.resolve({
      data: { data: { settings: data, entitlements: { direct_purchase_roles: data.direct_purchase_roles } } },
    })),
    uploadLogo: vi.fn(),
    removeLogo: vi.fn(),
  },
}))

function renderPage(qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })) {
  return render(<QueryClientProvider client={qc}><AuthProvider><BusinessSettingsPage /></AuthProvider></QueryClientProvider>)
}

describe('BusinessSettingsPage', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('shows the current roles with admin always checked and disabled', () => {
    signIn('admin', makeEntitlements({ direct_purchase_roles: ['admin', 'store_keeper'] }))
    renderPage()
    expect(screen.getByText('Who can receive purchases directly into a shop')).toBeInTheDocument()
    const admin = screen.getByRole('checkbox', { name: /admin/i })
    expect(admin).toBeChecked()
    expect(admin).toBeDisabled()
    expect(screen.getByRole('checkbox', { name: /store keeper/i })).toBeChecked()
    expect(screen.getByRole('checkbox', { name: /seller/i })).not.toBeChecked()
  })

  it('saves the chosen roles', async () => {
    signIn('admin', makeEntitlements({ direct_purchase_roles: ['admin', 'store_keeper'] }))
    renderPage()
    const user = userEvent.setup()
    await user.click(screen.getByRole('checkbox', { name: /store keeper/i }))
    await user.click(screen.getByRole('checkbox', { name: /seller/i }))
    await user.click(screen.getByRole('button', { name: 'Save' }))
    await vi.waitFor(() => expect(businessApi.updateSettings).toHaveBeenCalledWith({ direct_purchase_roles: ['admin', 'seller'] }))
  })
})

describe('BusinessSettingsPage re-sync', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })
  const me = (roles: DirectPurchaseRole[]) => ({ id: 1, role: 'admin', business: { id: 1, name: 'Biz', entitlements: makeEntitlements({ direct_purchase_roles: roles }) } })

  it('follows refreshed entitlements while the form is untouched', async () => {
    signIn('admin', makeEntitlements({ direct_purchase_roles: ['admin', 'store_keeper'] }))
    const qc = new QueryClient()
    renderPage(qc)
    expect(screen.getByRole('checkbox', { name: /seller/i })).not.toBeChecked()
    act(() => { qc.setQueryData(['me'], me(['admin', 'seller'])) })
    await vi.waitFor(() => expect(screen.getByRole('checkbox', { name: /seller/i })).toBeChecked())
    expect(screen.getByRole('checkbox', { name: /store keeper/i })).not.toBeChecked()
  })

  it('keeps unsaved edits when entitlements refresh', async () => {
    signIn('admin', makeEntitlements({ direct_purchase_roles: ['admin', 'store_keeper'] }))
    const qc = new QueryClient()
    renderPage(qc)
    await userEvent.setup().click(screen.getByRole('checkbox', { name: /store keeper/i }))
    act(() => { qc.setQueryData(['me'], me(['admin', 'store_keeper', 'seller'])) })
    await new Promise(r => setTimeout(r, 20)) // let the query notification land
    expect(screen.getByRole('checkbox', { name: /store keeper/i })).not.toBeChecked()
    expect(screen.getByRole('checkbox', { name: /seller/i })).not.toBeChecked()
  })
})
