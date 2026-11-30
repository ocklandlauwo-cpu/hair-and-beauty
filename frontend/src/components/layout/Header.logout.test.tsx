import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { render, screen, fireEvent } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import type { InternalAxiosRequestConfig } from 'axios'
import api from '@/lib/axios'
import { AuthProvider } from '@/contexts/AuthContext'
import Header from './Header'

// Real authApi + axios; the adapter answers 401 for the expired impersonation token.
const sent: { url: string; auth: unknown }[] = []
const originalAdapter = api.defaults.adapter

describe('Header sign-out with an expired impersonation token', () => {
  beforeEach(() => {
    localStorage.clear()
    sent.length = 0
    Object.defineProperty(window, 'location', { value: { href: '/' }, writable: true })
    api.defaults.adapter = (config: InternalAxiosRequestConfig) => {
      sent.push({ url: config.url ?? '', auth: config.headers.Authorization })
      if (config.headers.Authorization === 'Bearer imp-token') {
        return Promise.reject({ isAxiosError: true, config, response: { status: 401, data: {}, headers: {}, config, statusText: 'Unauthorized' } })
      }
      return Promise.resolve({ data: { data: [] }, status: 200, statusText: 'OK', headers: {}, config })
    }
  })
  afterEach(() => { api.defaults.adapter = originalAdapter })

  it('still revokes the super admin token, clears storage and does not go back to /platform', async () => {
    localStorage.setItem('platform_auth_token', 'sa-token')
    localStorage.setItem('platform_auth_user', JSON.stringify({ id: 9, name: 'Super', role: 'super_admin' }))
    localStorage.setItem('auth_token', 'imp-token')
    localStorage.setItem('auth_user', JSON.stringify({
      id: 5, name: 'Jane Admin', email: 'j@t.test', role: 'admin', location_id: null, is_active: true,
      business: { id: 7, name: 'Salon One' }, impersonation: { expires_at: '2026-11-30T12:00:00Z' },
    }))
    const router = createMemoryRouter(
      [
        { path: '/', element: <Header onMenuClick={() => {}} /> },
        { path: '/biashara-kidigit', element: <div>login page</div> },
      ],
      { initialEntries: ['/'] },
    )
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
    render(<QueryClientProvider client={qc}><AuthProvider><RouterProvider router={router} /></AuthProvider></QueryClientProvider>)

    fireEvent.click(screen.getByRole('button', { name: 'Sign out' }))

    expect(await screen.findByText('login page')).toBeInTheDocument()
    await vi.waitFor(() => expect(sent.filter((r) => r.auth === 'Bearer sa-token')).toHaveLength(1))
    expect(sent.find((r) => r.auth === 'Bearer sa-token')?.url).toBe('/auth/logout')
    expect(localStorage.length).toBe(0)
    expect(window.location.href).not.toContain('/platform')
  })
})
