import { describe, it, expect, beforeEach, vi } from 'vitest'
import { renderHook, act } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider, useAuth } from './AuthContext'
import type { User } from '@/types'
import { authApi } from '@/api/auth'

vi.mock('@/api/auth', () => ({
  authApi: { endImpersonation: vi.fn(), endImpersonationAs: vi.fn(), logoutAs: vi.fn() },
}))

const mockUser: User = { id: 1, name: 'Admin', email: 'admin@test.com', role: 'admin', location_id: null, is_active: true, created_at: '', updated_at: '' }

let queryClient: QueryClient

const wrapper = ({ children }: { children: React.ReactNode }) => (
  <QueryClientProvider client={queryClient}>
    <AuthProvider>{children}</AuthProvider>
  </QueryClientProvider>
)

beforeEach(() => {
  localStorage.clear()
  queryClient = new QueryClient()
})

describe('AuthContext', () => {
  it('starts unauthenticated', () => {
    const { result } = renderHook(() => useAuth(), { wrapper })
    expect(result.current.isAuthenticated).toBe(false)
    expect(result.current.user).toBeNull()
  })

  it('login sets user and token', () => {
    const { result } = renderHook(() => useAuth(), { wrapper })
    act(() => { result.current.login('tok123', mockUser) })
    expect(result.current.isAuthenticated).toBe(true)
    expect(result.current.user?.email).toBe('admin@test.com')
    expect(localStorage.getItem('auth_token')).toBe('tok123')
  })

  it('logout clears user and storage', () => {
    const { result } = renderHook(() => useAuth(), { wrapper })
    act(() => { result.current.login('tok', mockUser) })
    act(() => { result.current.logout() })
    expect(result.current.isAuthenticated).toBe(false)
    expect(localStorage.getItem('auth_token')).toBeNull()
  })

  it('logout and login clear cached queries from the previous user', () => {
    const { result } = renderHook(() => useAuth(), { wrapper })
    act(() => { result.current.login('tok', mockUser) })

    queryClient.setQueryData(['stock-low'], [{ product_id: 1 }])
    act(() => { result.current.logout() })
    expect(queryClient.getQueryData(['stock-low'])).toBeUndefined()

    queryClient.setQueryData(['stock-low'], [{ product_id: 2 }])
    act(() => { result.current.login('tok2', { ...mockUser, role: 'seller' }) })
    expect(queryClient.getQueryData(['stock-low'])).toBeUndefined()
  })

  describe('impersonation round trip', () => {
    const superAdmin: User = { ...mockUser, id: 9, name: 'Super', email: 'sa@test.com', role: 'super_admin' }
    const bizAdmin: User = { ...mockUser, id: 5, name: 'Jane', business: { id: 7, name: 'Salon One' } }

    it('keeps the super admin token aside and restores it on exit', async () => {
      vi.mocked(authApi.endImpersonationAs).mockResolvedValue({ data: { message: 'ok' } } as never)
      const { result } = renderHook(() => useAuth(), { wrapper })
      act(() => { result.current.login('sa-token', superAdmin) })

      act(() => { result.current.startImpersonation('imp-token', bizAdmin, '2026-11-28T12:00:00Z') })
      expect(localStorage.getItem('auth_token')).toBe('imp-token')
      expect(localStorage.getItem('platform_auth_token')).toBe('sa-token')
      expect(result.current.user?.name).toBe('Jane')
      expect(result.current.user?.impersonation).toEqual({ expires_at: '2026-11-28T12:00:00Z' })
      expect(result.current.isImpersonating).toBe(true)

      let path = ''
      await act(async () => { path = await result.current.endImpersonation() })
      // Sent with the impersonation token explicitly, so an expired token can't trigger the 401 redirect.
      expect(authApi.endImpersonationAs).toHaveBeenCalledWith('imp-token')
      expect(localStorage.getItem('auth_token')).toBe('sa-token')
      expect(JSON.parse(localStorage.getItem('auth_user') ?? '{}').role).toBe('super_admin')
      expect(localStorage.getItem('platform_auth_token')).toBeNull()
      expect(localStorage.getItem('platform_auth_user')).toBeNull()
      expect(result.current.user?.role).toBe('super_admin')
      expect(result.current.isImpersonating).toBe(false)
      expect(path).toBe('/platform/businesses/7')
    })

    it('restores the super admin even when ending on the server fails', async () => {
      vi.mocked(authApi.endImpersonationAs).mockRejectedValue(new Error('Network Error'))
      const { result } = renderHook(() => useAuth(), { wrapper })
      act(() => { result.current.login('sa-token', superAdmin) })
      act(() => { result.current.startImpersonation('imp-token', bizAdmin, '2026-11-28T12:00:00Z') })

      await act(async () => { await result.current.endImpersonation() })
      expect(localStorage.getItem('auth_token')).toBe('sa-token')
      expect(result.current.user?.role).toBe('super_admin')
    })

    it('logs out fully when there is no stashed super admin session to restore', async () => {
      vi.mocked(authApi.endImpersonationAs).mockResolvedValue({ data: { message: 'ok' } } as never)
      const { result } = renderHook(() => useAuth(), { wrapper })
      act(() => { result.current.login('sa-token', superAdmin) })
      act(() => { result.current.startImpersonation('imp-token', bizAdmin, '2026-11-28T12:00:00Z') })
      localStorage.removeItem('platform_auth_token')
      localStorage.removeItem('platform_auth_user')

      let path = ''
      await act(async () => { path = await result.current.endImpersonation() })
      expect(result.current.user).toBeNull()
      expect(localStorage.length).toBe(0)
      expect(path).toBe('/biashara-kidigit')
    })

    it('logout also forgets a stashed super admin session', () => {
      const { result } = renderHook(() => useAuth(), { wrapper })
      act(() => { result.current.login('sa-token', superAdmin) })
      act(() => { result.current.startImpersonation('imp-token', bizAdmin, '2026-11-28T12:00:00Z') })
      act(() => { result.current.logout() })
      expect(localStorage.getItem('platform_auth_token')).toBeNull()
      expect(localStorage.getItem('auth_token')).toBeNull()
    })
  })
})
