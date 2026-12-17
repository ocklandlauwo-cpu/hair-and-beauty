import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { authApi } from '@/api/auth'
import LoginForm from './LoginForm'

vi.mock('@/api/auth', () => ({ authApi: { login: vi.fn(), twoFactorChallenge: vi.fn(), me: vi.fn() } }))

const user = { id: 1, name: 'Eli', email: 'eli@x.test', role: 'admin', location_id: null, is_active: true, created_at: '', updated_at: '' }

function renderForm() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <AuthProvider>
        <MemoryRouter initialEntries={['/login']}>
          <Routes>
            <Route path="/login" element={<LoginForm />} />
            <Route path="/" element={<p>home page</p>} />
          </Routes>
        </MemoryRouter>
      </AuthProvider>
    </QueryClientProvider>,
  )
}

async function passwordStep() {
  const u = userEvent.setup()
  await u.type(screen.getByLabelText('Email or phone number'), 'eli@x.test')
  await u.type(screen.getByLabelText('Password'), 'secret123')
  await u.click(screen.getByRole('button', { name: 'Sign in' }))
  return u
}

describe('Login with two-step login', () => {
  beforeEach(() => { vi.clearAllMocks(); localStorage.clear() })

  it('asks for the app code after the password and signs in with it', async () => {
    vi.mocked(authApi.login).mockResolvedValue({ data: { data: { two_factor_required: true, challenge: 'ch-1' } } } as never)
    vi.mocked(authApi.twoFactorChallenge).mockResolvedValue({ data: { data: { token: 't', user } } } as never)
    renderForm()
    const u = await passwordStep()

    const code = await screen.findByLabelText('Code')
    await u.type(code, '123456')
    await u.click(screen.getByRole('button', { name: 'Verify' }))
    await waitFor(() => expect(authApi.twoFactorChallenge).toHaveBeenCalledWith({ challenge: 'ch-1', code: '123456' }))
    expect(await screen.findByText('home page')).toBeInTheDocument()
  })

  it('switches to a recovery code and shows a wrong-code message', async () => {
    vi.mocked(authApi.login).mockResolvedValue({ data: { data: { two_factor_required: true, challenge: 'ch-2' } } } as never)
    vi.mocked(authApi.twoFactorChallenge).mockRejectedValue(Object.assign(new Error('x'), {
      isAxiosError: true, response: { status: 422, data: { errors: { code: ['That code is not right, or the sign-in took too long. Try again.'] } } },
    }))
    renderForm()
    const u = await passwordStep()

    await u.click(await screen.findByRole('button', { name: 'Use a recovery code' }))
    await u.type(screen.getByLabelText('Recovery code'), 'abcde-fghjk')
    await u.click(screen.getByRole('button', { name: 'Verify' }))
    await waitFor(() => expect(authApi.twoFactorChallenge).toHaveBeenCalledWith({ challenge: 'ch-2', recovery_code: 'abcde-fghjk' }))
    expect(await screen.findByText(/That code is not right/)).toBeInTheDocument()
  })
})
