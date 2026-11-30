import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen, act } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import type { InternalAxiosRequestConfig } from 'axios'
import api from '@/lib/axios'
import { AuthProvider } from '@/contexts/AuthContext'
import AppLayout from './AppLayout'

// Capture the idle timeout handler instead of waiting for real inactivity.
const timer = vi.hoisted(() => ({ onTimeout: null as null | (() => Promise<void>) }))
vi.mock('@/hooks/useIdleTimer', () => ({
  useIdleTimer: (_onWarn: () => void, onTimeout: () => Promise<void>) => {
    timer.onTimeout = onTimeout
    return { reset: () => {} }
  },
}))

const sent: { url: string; auth: unknown }[] = []
const originalAdapter = api.defaults.adapter

describe('AppLayout idle timeout while impersonating', () => {
  beforeEach(() => {
    localStorage.clear()
    sent.length = 0
    api.defaults.adapter = (config: InternalAxiosRequestConfig) => {
      sent.push({ url: config.url ?? '', auth: config.headers.Authorization })
      return Promise.resolve({ data: { data: [] }, status: 200, statusText: 'OK', headers: {}, config })
    }
  })
  afterEach(() => { api.defaults.adapter = originalAdapter })

  it('signs out fully: revokes both the impersonation and the super admin tokens', async () => {
    localStorage.setItem('platform_auth_token', 'sa-token')
    localStorage.setItem('platform_auth_user', JSON.stringify({ id: 9, name: 'Super', role: 'super_admin' }))
    localStorage.setItem('auth_token', 'imp-token')
    localStorage.setItem('auth_user', JSON.stringify({
      id: 5, name: 'Jane Admin', email: 'j@t.test', role: 'admin', location_id: null, is_active: true,
      business: { id: 7, name: 'Salon One' }, impersonation: { expires_at: '2026-11-30T12:00:00Z' },
    }))
    const router = createMemoryRouter(
      [
        { path: '/', element: <AppLayout />, children: [{ index: true, element: <div>content</div> }] },
        { path: '/biashara-kidigit', element: <div>login page</div> },
      ],
      { initialEntries: ['/'] },
    )
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
    render(<QueryClientProvider client={qc}><AuthProvider><RouterProvider router={router} /></AuthProvider></QueryClientProvider>)

    await act(async () => { await timer.onTimeout!() })

    expect(await screen.findByText('login page')).toBeInTheDocument()
    await vi.waitFor(() => expect(sent.filter((r) => r.url === '/auth/logout')).toHaveLength(2))
    const logouts = sent.filter((r) => r.url === '/auth/logout').map((r) => r.auth)
    expect(logouts).toEqual(['Bearer imp-token', 'Bearer sa-token'])
    expect(localStorage.length).toBe(0)
  })
})
