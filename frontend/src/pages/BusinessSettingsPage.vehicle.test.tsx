import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import BusinessSettingsPage from './BusinessSettingsPage'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { signInVehicle } from '@/test/entitlements'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })), create: vi.fn(), update: vi.fn() },
}))
vi.mock('@/api/sms', async (orig) => ({
  ...(await orig<typeof import('@/api/sms')>()),
}))

describe('BusinessSettingsPage for a vehicle business', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('shows only the branding card', () => {
    signInVehicle()
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<QueryClientProvider client={qc}><AuthProvider><BusinessSettingsPage /></AuthProvider></QueryClientProvider>)
    expect(screen.getByText('Business identity')).toBeInTheDocument()
    expect(screen.getByLabelText('Display name')).toBeInTheDocument()
    expect(screen.queryByLabelText('Default wholesale threshold')).toBeNull()
    expect(screen.queryByText('Who can receive purchases directly into a shop')).toBeNull()
    expect(screen.queryByText(/payment methods/i)).toBeNull()
    expect(screen.queryByText(/sms/i)).toBeNull()
    expect(paymentMethodsApi.list).not.toHaveBeenCalled()
  })
})
