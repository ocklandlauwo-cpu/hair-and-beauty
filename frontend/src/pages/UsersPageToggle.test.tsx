import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import UsersPage from './UsersPage'
import { usersApi } from '@/api/users'
import { toast } from 'sonner'
import { makeEntitlements, signIn } from '@/test/entitlements'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))
vi.mock('@/api/users', () => ({
  usersApi: {
    list: vi.fn(() => Promise.resolve({ data: {
      data: [{ id: 5, name: 'Zed Seller', email: 'z@x.com', role: 'seller', location_id: null, is_active: false, created_at: '', updated_at: '' }],
      meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 },
    } })),
    update: vi.fn(),
  },
}))
vi.mock('@/api/roles', () => ({ rolesApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))
vi.mock('@/api/locations', () => ({
  locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) },
}))

describe('Users page Activate toggle', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('shows the server message when activating hits the user limit', async () => {
    signIn('admin', makeEntitlements())
    const message = 'Your plan allows 3 users. Contact Biashara Kidigit to add more.'
    vi.mocked(usersApi.update).mockRejectedValueOnce(
      Object.assign(new Error('x'), { isAxiosError: true, response: { status: 422, data: { code: 'plan_limit_reached', message } } }),
    )
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter><UsersPage /></MemoryRouter></AuthProvider></QueryClientProvider>)
    await userEvent.setup().click(await screen.findByRole('button', { name: /activate zed seller/i }))
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith(message))
  })
})
