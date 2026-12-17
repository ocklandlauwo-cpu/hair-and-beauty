import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { authApi } from '@/api/auth'
import TwoFactorPage from './TwoFactorPage'

vi.mock('@/api/auth', () => ({
  authApi: { twoFactorStatus: vi.fn(), twoFactorSetup: vi.fn(), twoFactorConfirm: vi.fn(), twoFactorRecoveryCodes: vi.fn(), twoFactorDisable: vi.fn() },
}))
vi.mock('qrcode', () => ({ default: { toDataURL: vi.fn().mockResolvedValue('data:image/png;base64,AAAA') } }))

const ok = <T,>(data: T) => ({ data: { data } }) as never
const codes = Array.from({ length: 10 }, (_, i) => `AAAA${i}-BBBB${i}`)

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><TwoFactorPage /></QueryClientProvider>)
}

describe('TwoFactorPage', () => {
  beforeEach(() => vi.clearAllMocks())

  it('turns on: password, QR and key, code, then shows the recovery codes', async () => {
    vi.mocked(authApi.twoFactorStatus).mockResolvedValue(ok({ allowed: true, enabled: false, recovery_codes_left: 0 }))
    vi.mocked(authApi.twoFactorSetup).mockResolvedValue(ok({ secret: 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', otpauth_uri: 'otpauth://totp/x' }))
    vi.mocked(authApi.twoFactorConfirm).mockResolvedValue(ok({ recovery_codes: codes }))
    renderPage()
    const u = userEvent.setup()

    await u.type(await screen.findByLabelText('Your password'), 'secret123')
    await u.click(screen.getByRole('button', { name: 'Turn on' }))
    await waitFor(() => expect(authApi.twoFactorSetup).toHaveBeenCalledWith('secret123'))
    expect(await screen.findByAltText('QR code for your authenticator app')).toBeInTheDocument()
    expect(screen.getByLabelText('Set-up key')).toHaveTextContent('JBSW Y3DP')

    await u.type(screen.getByLabelText('Code from the app'), '123456')
    await u.click(screen.getByRole('button', { name: 'Turn on' }))
    await waitFor(() => expect(authApi.twoFactorConfirm).toHaveBeenCalledWith('123456'))
    const list = await screen.findByRole('list', { name: 'Recovery codes' })
    expect(list.querySelectorAll('li')).toHaveLength(10)
  })

  it('turns off with the password when on', async () => {
    vi.mocked(authApi.twoFactorStatus).mockResolvedValue(ok({ allowed: true, enabled: true, recovery_codes_left: 2 }))
    vi.mocked(authApi.twoFactorDisable).mockResolvedValue(ok({ enabled: false }))
    renderPage()
    const u = userEvent.setup()

    expect(await screen.findByText(/make new ones soon/)).toBeInTheDocument()
    await u.click(screen.getByRole('button', { name: 'Turn off' }))
    await u.type(screen.getByLabelText('Your password, to turn it off'), 'secret123')
    await u.click(screen.getByRole('button', { name: 'Turn off' }))
    await waitFor(() => expect(authApi.twoFactorDisable).toHaveBeenCalledWith('secret123'))
  })

  it('tells a non-admin it is for admins', async () => {
    vi.mocked(authApi.twoFactorStatus).mockResolvedValue(ok({ allowed: false, enabled: false, recovery_codes_left: 0 }))
    renderPage()
    expect(await screen.findByText('Two-step login is available to admins.')).toBeInTheDocument()
    expect(screen.queryByLabelText('Your password')).toBeNull()
  })
})
