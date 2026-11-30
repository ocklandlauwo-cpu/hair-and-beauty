import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import { AuthProvider } from '@/contexts/AuthContext'
import { authApi } from '@/api/auth'
import ImpersonationBanner from './ImpersonationBanner'

vi.mock('@/api/auth', () => ({
  authApi: { endImpersonationAs: vi.fn(() => Promise.resolve({ data: { message: 'ok' } })) },
}))

const impersonated = {
  id: 5, name: 'Jane Admin', email: 'jane@salon.test', role: 'admin', location_id: null, is_active: true,
  business: { id: 7, name: 'Salon One' }, impersonation: { expires_at: '2026-11-28T12:00:00Z' },
  created_at: '', updated_at: '',
}
const superAdmin = { ...impersonated, id: 9, name: 'Super', role: 'super_admin', business: null, impersonation: null }

function setup() {
  const router = createMemoryRouter(
    [
      { path: '/', element: <ImpersonationBanner /> },
      { path: '/platform/businesses/:id', element: <div>business detail</div> },
    ],
    { initialEntries: ['/'] },
  )
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(
    <QueryClientProvider client={qc}>
      <AuthProvider>
        <RouterProvider router={router} />
      </AuthProvider>
    </QueryClientProvider>,
  )
}

describe('ImpersonationBanner', () => {
  beforeEach(() => {
    localStorage.clear()
    vi.clearAllMocks()
  })

  it('renders nothing for a normal session', () => {
    localStorage.setItem('auth_token', 'tok')
    localStorage.setItem('auth_user', JSON.stringify({ ...impersonated, impersonation: null }))
    setup()
    expect(screen.queryByText(/viewing/i)).not.toBeInTheDocument()
  })

  it('shows who is being viewed and exits back to the business', async () => {
    localStorage.setItem('platform_auth_token', 'sa-token')
    localStorage.setItem('platform_auth_user', JSON.stringify(superAdmin))
    localStorage.setItem('auth_token', 'imp-token')
    localStorage.setItem('auth_user', JSON.stringify(impersonated))
    setup()

    const banner = screen.getByRole('status')
    expect(banner).toHaveTextContent('Viewing Salon One as Jane Admin — Exit')
    expect(banner.className).toContain('fixed')
    expect(banner.className).toContain('bg-amber')

    await userEvent.click(screen.getByRole('button', { name: 'Exit' }))
    expect(await screen.findByText('business detail')).toBeInTheDocument()
    expect(authApi.endImpersonationAs).toHaveBeenCalledWith('imp-token')
    expect(localStorage.getItem('auth_token')).toBe('sa-token')
    expect(localStorage.getItem('platform_auth_token')).toBeNull()
  })
})
