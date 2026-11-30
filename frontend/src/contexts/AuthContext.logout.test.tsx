import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { renderHook, act } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { InternalAxiosRequestConfig } from 'axios'
import api from '@/lib/axios'
import { AuthProvider, useAuth } from './AuthContext'
import type { User } from '@/types'

// Real authApi + axios; only the HTTP adapter is replaced, so the Authorization headers are the ones actually sent.
const sent: { url: string; auth: string | undefined }[] = []
const originalAdapter = api.defaults.adapter

const base: User = { id: 1, name: 'Admin', email: 'a@test.com', role: 'admin', location_id: null, is_active: true, created_at: '', updated_at: '' }
const superAdmin: User = { ...base, id: 9, name: 'Super', role: 'super_admin' }
const bizAdmin: User = { ...base, id: 5, name: 'Jane', business: { id: 7, name: 'Salon One' } }

let queryClient: QueryClient
const wrapper = ({ children }: { children: React.ReactNode }) => (
  <QueryClientProvider client={queryClient}><AuthProvider>{children}</AuthProvider></QueryClientProvider>
)

describe('logout while impersonating', () => {
  beforeEach(() => {
    localStorage.clear()
    sent.length = 0
    queryClient = new QueryClient()
    api.defaults.adapter = (config: InternalAxiosRequestConfig) => {
      sent.push({ url: config.url ?? '', auth: config.headers?.Authorization as string | undefined })
      return Promise.resolve({ data: {}, status: 200, statusText: 'OK', headers: {}, config })
    }
  })
  afterEach(() => { api.defaults.adapter = originalAdapter })

  it('revokes the impersonation token (ending it) and the stashed super admin token, then clears storage', async () => {
    const { result } = renderHook(() => useAuth(), { wrapper })
    act(() => { result.current.login('sa-token', superAdmin) })
    act(() => { result.current.startImpersonation('imp-token', bizAdmin, '2026-11-28T12:00:00Z') })

    act(() => { result.current.logout() })

    await vi.waitFor(() => expect(sent).toHaveLength(2))
    expect(sent[0]).toEqual({ url: '/auth/logout', auth: 'Bearer imp-token' })
    expect(sent[1]).toEqual({ url: '/auth/logout', auth: 'Bearer sa-token' })
    expect(localStorage.length).toBe(0)
    expect(result.current.user).toBeNull()
  })

  it('revokes only the current token for a normal logout', async () => {
    const { result } = renderHook(() => useAuth(), { wrapper })
    act(() => { result.current.login('sa-token', superAdmin) })
    act(() => { result.current.logout() })
    await vi.waitFor(() => expect(sent).toHaveLength(1))
    await new Promise((r) => setTimeout(r, 10))
    expect(sent).toEqual([{ url: '/auth/logout', auth: 'Bearer sa-token' }])
    expect(localStorage.length).toBe(0)
  })

  it('still clears everything when the server calls fail', async () => {
    api.defaults.adapter = (config: InternalAxiosRequestConfig) => {
      sent.push({ url: config.url ?? '', auth: config.headers?.Authorization as string | undefined })
      return Promise.reject({ isAxiosError: true, config, response: { status: 401, data: {}, headers: {}, config, statusText: 'Unauthorized' } })
    }
    Object.defineProperty(window, 'location', { value: { href: '/' }, writable: true })
    const { result } = renderHook(() => useAuth(), { wrapper })
    act(() => { result.current.login('sa-token', superAdmin) })
    act(() => { result.current.startImpersonation('imp-token', bizAdmin, '2026-11-28T12:00:00Z') })
    act(() => { result.current.logout() })

    await vi.waitFor(() => expect(sent).toHaveLength(2))
    expect(sent[1]).toEqual({ url: '/auth/logout', auth: 'Bearer sa-token' })
    expect(localStorage.length).toBe(0)
    // These clean-up calls must not trigger the 401 redirect.
    expect(window.location.href).toBe('/')
  })
})
