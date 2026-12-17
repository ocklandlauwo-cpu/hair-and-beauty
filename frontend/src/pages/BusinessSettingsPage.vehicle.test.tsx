import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import BusinessSettingsPage from './BusinessSettingsPage'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { businessApi } from '@/api/business'
import { signInVehicle } from '@/test/entitlements'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })), create: vi.fn(), update: vi.fn() },
}))
vi.mock('@/api/business', async (orig) => ({
  ...(await orig<typeof import('@/api/business')>()),
  businessApi: {
    updateSettings: vi.fn(() => Promise.resolve({ data: { data: { settings: {}, entitlements: {} } } })),
    uploadLogo: vi.fn(),
    removeLogo: vi.fn(),
  },
}))

const renderPage = () => {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><BusinessSettingsPage /></AuthProvider></QueryClientProvider>)
}

describe('BusinessSettingsPage for a vehicle business', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('shows the branding card and the payment SMS switch only', () => {
    signInVehicle()
    renderPage()
    expect(screen.getByText('Business identity')).toBeInTheDocument()
    expect(screen.getByLabelText('Display name')).toBeInTheDocument()
    expect(screen.queryByLabelText('Default wholesale threshold')).toBeNull()
    expect(screen.queryByText('Who can receive purchases directly into a shop')).toBeNull()
    expect(screen.queryByText(/payment methods/i)).toBeNull()
    expect(screen.queryByText(/sales summar/i)).toBeNull()
    expect(paymentMethodsApi.list).not.toHaveBeenCalled()
    // Payment SMS is on when never set.
    expect(screen.getByLabelText('Send payment SMS to drivers')).toBeChecked()
  })

  it('turns payment SMS off', async () => {
    signInVehicle()
    renderPage()
    await userEvent.click(screen.getByLabelText('Send payment SMS to drivers'))
    await waitFor(() => expect(businessApi.updateSettings).toHaveBeenCalledWith({ rent_payment_sms: false }))
  })

  it('saves the contract terms written by the business', async () => {
    signInVehicle()
    renderPage()
    const sw = screen.getByLabelText('Masharti (Kiswahili)')
    const en = screen.getByLabelText('Terms (English)')
    expect(screen.getByRole('button', { name: 'Save terms' })).toBeDisabled()
    await userEvent.type(sw, 'Dereva atatunza chombo.')
    await userEvent.type(en, 'The driver keeps the vehicle in good order.')
    await userEvent.click(screen.getByRole('button', { name: 'Save terms' }))
    await waitFor(() => expect(businessApi.updateSettings).toHaveBeenCalledWith({
      contract_terms_sw: 'Dereva atatunza chombo.', contract_terms_en: 'The driver keeps the vehicle in good order.',
    }))
  })
})
