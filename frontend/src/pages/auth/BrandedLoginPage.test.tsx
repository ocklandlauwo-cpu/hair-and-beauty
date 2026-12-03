import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { authApi } from '@/api/auth'
import BrandedLoginPage from './BrandedLoginPage'
import Header from '@/components/layout/Header'
import LoginPage from './LoginPage'
import { loginPath } from '@/lib/brandedLogin'

vi.mock('@/api/auth', () => ({
  authApi: { login: vi.fn(), logoutAs: vi.fn(), me: vi.fn(), publicBusiness: vi.fn(), endImpersonationAs: vi.fn() },
}))

function renderAt(path: string) {
  const router = createMemoryRouter(
    [
      { path: '/biashara-kidigit', element: <LoginPage /> },
      { path: '/biashara-kidigit/:slug', element: <BrandedLoginPage /> },
      { path: '/platform/businesses', element: <div>platform</div> },
      { path: '/', element: <div>home</div> },
    ],
    { initialEntries: [path] },
  )
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={qc}><AuthProvider><RouterProvider router={router} /></AuthProvider></QueryClientProvider>)
  return router
}

describe('BrandedLoginPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
  })

  it('shows the business logo and name with "powered by Biashara Kidigit"', async () => {
    vi.mocked(authApi.publicBusiness).mockResolvedValue({ data: { data: { name: 'Zuri Salon', logo_url: 'http://x/storage/logos/1.png' } } } as never)
    renderAt('/biashara-kidigit/zuri')
    expect(await screen.findByRole('heading', { name: 'Zuri Salon' })).toBeInTheDocument()
    expect(screen.getByText('powered by Biashara Kidigit')).toBeInTheDocument()
    expect(screen.getByRole('img', { name: 'Zuri Salon logo' })).toHaveAttribute('src', 'http://x/storage/logos/1.png')
    expect(authApi.publicBusiness).toHaveBeenCalledWith('zuri')
  })

  it('shows "Business not found" with a link to the general login for an unknown slug', async () => {
    vi.mocked(authApi.publicBusiness).mockRejectedValue({ isAxiosError: true, response: { status: 404, data: { message: 'Business not found.' } } })
    renderAt('/biashara-kidigit/nope')
    expect(await screen.findByText('Business not found')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Go to the sign-in page' })).toHaveAttribute('href', '/biashara-kidigit')
  })

  it('sends business_slug on login and remembers the slug', async () => {
    vi.mocked(authApi.publicBusiness).mockResolvedValue({ data: { data: { name: 'Zuri Salon', logo_url: null } } } as never)
    vi.mocked(authApi.login).mockResolvedValue({
      data: { data: { token: 't', user: { id: 1, name: 'A', email: 'a@x', role: 'seller', location_id: 1, is_active: true, created_at: '', updated_at: '' } } },
    } as never)
    const router = renderAt('/biashara-kidigit/zuri')
    await screen.findByRole('heading', { name: 'Zuri Salon' })
    await userEvent.type(screen.getByLabelText('Email or phone number'), 'a@x')
    await userEvent.type(screen.getByLabelText('Password'), 'secret')
    await userEvent.click(screen.getByRole('button', { name: 'Sign in' }))
    await waitFor(() => expect(authApi.login).toHaveBeenCalledWith({ login: 'a@x', password: 'secret', business_slug: 'zuri' }))
    await waitFor(() => expect(router.state.location.pathname).toBe('/'))
    expect(localStorage.getItem('login_business_slug')).toBe('zuri')
  })
})

describe('sign-out with a remembered business', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
    vi.mocked(authApi.logoutAs).mockResolvedValue({} as never)
  })

  function renderHeader() {
    const router = createMemoryRouter(
      [
        { path: '/', element: <Header onMenuClick={() => {}} /> },
        { path: '/biashara-kidigit', element: <div>general login</div> },
        { path: '/biashara-kidigit/:slug', element: <div>branded login</div> },
      ],
      { initialEntries: ['/'] },
    )
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
    render(<QueryClientProvider client={qc}><AuthProvider><RouterProvider router={router} /></AuthProvider></QueryClientProvider>)
    return router
  }

  const signInStored = () => {
    localStorage.setItem('auth_token', 'tok')
    localStorage.setItem('auth_user', JSON.stringify({
      id: 1, name: 'A', email: 'a@x', role: 'seller', location_id: 1, is_active: true,
      business: { id: 1, name: 'Legal', display_name: 'Zuri Salon', logo_url: null }, created_at: '', updated_at: '',
    }))
  }

  it('returns to the remembered branded login page', async () => {
    signInStored()
    localStorage.setItem('login_business_slug', 'zuri')
    const router = renderHeader()
    expect(screen.getByText('Zuri Salon')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Sign out' }))
    await waitFor(() => expect(router.state.location.pathname).toBe('/biashara-kidigit/zuri'))
    expect(localStorage.getItem('login_business_slug')).toBe('zuri')
  })

  it('returns to the general login without a remembered slug', async () => {
    signInStored()
    const router = renderHeader()
    await userEvent.click(screen.getByRole('button', { name: 'Sign out' }))
    await waitFor(() => expect(router.state.location.pathname).toBe('/biashara-kidigit'))
  })
})

describe('branded login edge cases', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.clear()
  })

  it('shows the inactive message (not "Business not found") when sent there as inactive', async () => {
    vi.mocked(authApi.publicBusiness).mockRejectedValue({ isAxiosError: true, response: { status: 404, data: { message: 'Business not found.' } } })
    renderAt('/biashara-kidigit/zuri?reason=inactive')
    expect(await screen.findByText('This business account is not active.')).toBeInTheDocument()
    expect(screen.queryByText('Business not found')).toBeNull()
  })

  it('shows a retry message for a non-404 failure such as 429', async () => {
    vi.mocked(authApi.publicBusiness).mockRejectedValue({ isAxiosError: true, response: { status: 429, data: { message: 'Too Many Attempts.' } } })
    renderAt('/biashara-kidigit/zuri')
    expect(await screen.findByText("Couldn't load this business's login page")).toBeInTheDocument()
    expect(screen.queryByText('Business not found')).toBeNull()
    vi.mocked(authApi.publicBusiness).mockResolvedValue({ data: { data: { name: 'Zuri Salon', logo_url: null } } } as never)
    await userEvent.click(screen.getByRole('button', { name: 'Try again' }))
    expect(await screen.findByRole('heading', { name: 'Zuri Salon' })).toBeInTheDocument()
  })

  async function generalLogin(role: string) {
    vi.mocked(authApi.login).mockResolvedValue({
      data: { data: { token: 't', user: { id: 2, name: 'B', email: 'b@x', role, location_id: null, is_active: true, created_at: '', updated_at: '' } } },
    } as never)
    const router = renderAt('/biashara-kidigit')
    await userEvent.type(screen.getByLabelText('Email or phone number'), 'b@x')
    await userEvent.type(screen.getByLabelText('Password'), 'secret')
    await userEvent.click(screen.getByRole('button', { name: 'Sign in' }))
    await waitFor(() => expect(authApi.login).toHaveBeenCalledWith({ login: 'b@x', password: 'secret' }))
    return router
  }

  it('a general login clears a slug remembered by a previous user', async () => {
    localStorage.setItem('login_business_slug', 'zuri')
    const router = await generalLogin('admin')
    await waitFor(() => expect(router.state.location.pathname).toBe('/'))
    expect(localStorage.getItem('login_business_slug')).toBeNull()
    expect(loginPath()).toBe('/biashara-kidigit')
  })

  it('a super admin is never sent to a branded page', async () => {
    localStorage.setItem('login_business_slug', 'zuri')
    const router = await generalLogin('super_admin')
    await waitFor(() => expect(router.state.location.pathname).toBe('/platform/businesses'))
    expect(localStorage.getItem('login_business_slug')).toBeNull()
    expect(loginPath()).toBe('/biashara-kidigit')
  })
})
