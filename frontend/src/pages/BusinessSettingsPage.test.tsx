import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import BusinessSettingsPage from './BusinessSettingsPage'
import { businessApi } from '@/api/business'
import { makeEntitlements, signIn } from '@/test/entitlements'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))
vi.mock('@/api/business', () => ({
  businessApi: {
    updateSettings: vi.fn((data: { direct_purchase_roles: string[] }) => Promise.resolve({
      data: { data: { settings: data, entitlements: { direct_purchase_roles: data.direct_purchase_roles } } },
    })),
  },
}))

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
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
    await user.click(screen.getByRole('button', { name: /save/i }))
    await vi.waitFor(() => expect(businessApi.updateSettings).toHaveBeenCalledWith({ direct_purchase_roles: ['admin', 'seller'] }))
  })
})
