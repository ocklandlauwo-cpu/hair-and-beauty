import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { authApi } from '@/api/auth'
import LoginPage from './LoginPage'

vi.mock('@/api/auth', () => ({
  authApi: { login: vi.fn(), logout: vi.fn(), me: vi.fn() },
}))

function renderLogin() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <AuthProvider>
        <MemoryRouter>
          <LoginPage />
        </MemoryRouter>
      </AuthProvider>
    </QueryClientProvider>
  )
}

describe('LoginPage', () => {
  beforeEach(() => vi.clearAllMocks())

  it('renders the branded login form', () => {
    renderLogin()
    expect(screen.getByText('Biashara Kidigit')).toBeInTheDocument()
    expect(screen.getByText('Biashara Yako, Mkononi Mwako')).toBeInTheDocument()
    expect(screen.getByLabelText('Email or phone number')).toBeInTheDocument()
    expect(screen.getByLabelText(/password/i)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /sign in/i })).toBeInTheDocument()
  })

  it('submits a phone number as login', async () => {
    vi.mocked(authApi.login).mockRejectedValue(new Error('x'))
    renderLogin()
    await userEvent.type(screen.getByLabelText('Email or phone number'), '0754405596')
    await userEvent.type(screen.getByLabelText(/password/i), 'secret')
    await userEvent.click(screen.getByRole('button', { name: /sign in/i }))
    await waitFor(() =>
      expect(authApi.login).toHaveBeenCalledWith({ login: '0754405596', password: 'secret' }),
    )
    expect(await screen.findByText('Invalid login or password.')).toBeInTheDocument()
  })

  it('shows the server 422 message as-is', async () => {
    vi.mocked(authApi.login).mockRejectedValue({
      isAxiosError: true,
      response: { status: 422, data: { errors: { login: ['This business account is not active.'] } } },
    })
    renderLogin()
    await userEvent.type(screen.getByLabelText('Email or phone number'), 'a@b.com')
    await userEvent.type(screen.getByLabelText(/password/i), 'secret')
    await userEvent.click(screen.getByRole('button', { name: /sign in/i }))
    expect(await screen.findByText('This business account is not active.')).toBeInTheDocument()
  })

  it('requires the login field', async () => {
    renderLogin()
    await userEvent.type(screen.getByLabelText(/password/i), 'secret')
    await userEvent.click(screen.getByRole('button', { name: /sign in/i }))
    expect(await screen.findByText('Email or phone number is required')).toBeInTheDocument()
    expect(authApi.login).not.toHaveBeenCalled()
  })
})
