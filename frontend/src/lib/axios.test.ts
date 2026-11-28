import { describe, it, expect, vi, beforeEach } from 'vitest'
import type { AxiosAdapter, InternalAxiosRequestConfig } from 'axios'
import { toast } from 'sonner'
import api from './axios'

vi.mock('sonner', () => ({ toast: { error: vi.fn() } }))

function fail403(body: unknown): AxiosAdapter {
  return (config: InternalAxiosRequestConfig) =>
    Promise.reject({
      isAxiosError: true, config, response: { status: 403, data: body, headers: {}, config, statusText: 'Forbidden' },
    })
}

describe('axios 403 handling', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.setItem('auth_token', 't')
    localStorage.setItem('auth_user', '{}')
    Object.defineProperty(window, 'location', { value: { href: '/' }, writable: true })
  })

  it('toasts and rejects on subscription_read_only', async () => {
    const message = 'Your subscription has expired.'
    await expect(api.get('/x', { adapter: fail403({ code: 'subscription_read_only', message }) })).rejects.toBeDefined()
    expect(toast.error).toHaveBeenCalledWith(message)
    expect(localStorage.getItem('auth_token')).toBe('t')
  })

  it('clears auth and redirects on business_inactive', async () => {
    await expect(api.get('/x', { adapter: fail403({ code: 'business_inactive', message: 'm' }) })).rejects.toBeDefined()
    expect(localStorage.getItem('auth_token')).toBeNull()
    expect(window.location.href).toBe('/biashara-kidigit?reason=inactive')
  })

  it('ignores other 403s', async () => {
    await expect(api.get('/x', { adapter: fail403({ message: 'Unauthorized.' }) })).rejects.toBeDefined()
    expect(toast.error).not.toHaveBeenCalled()
    expect(localStorage.getItem('auth_token')).toBe('t')
  })
})
