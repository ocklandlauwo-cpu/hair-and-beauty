import { describe, it, expect, vi, beforeEach } from 'vitest'
import type { AxiosAdapter, InternalAxiosRequestConfig } from 'axios'
import { toast } from 'sonner'
import api from './axios'
import { apiErrorMessage } from './utils'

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

  it('toasts plan_feature_locked and module_disabled with the server message', async () => {
    const locked = 'Available on Professional plan — contact Biashara Kidigit.'
    await expect(api.get('/x', { adapter: fail403({ code: 'plan_feature_locked', feature: 'ai_reports', required_plan: 'Professional', message: locked }) })).rejects.toBeDefined()
    expect(toast.error).toHaveBeenCalledWith(locked)
    const disabled = 'This module is not enabled for your business.'
    await expect(api.get('/x', { adapter: fail403({ code: 'module_disabled', module: 'customers', message: disabled }) })).rejects.toBeDefined()
    expect(toast.error).toHaveBeenCalledWith(disabled)
    expect(localStorage.getItem('auth_token')).toBe('t')
  })

  it('does not toast plan_limit_reached (forms show it)', async () => {
    const adapter: AxiosAdapter = (config: InternalAxiosRequestConfig) => Promise.reject({
      isAxiosError: true, config,
      response: { status: 422, data: { code: 'plan_limit_reached', limit: 'users', max: 3, used: 3, message: 'm' }, headers: {}, config, statusText: '' },
    })
    await expect(api.get('/x', { adapter })).rejects.toBeDefined()
    expect(toast.error).not.toHaveBeenCalled()
  })

  it('ignores other 403s', async () => {
    await expect(api.get('/x', { adapter: fail403({ message: 'Unauthorized.' }) })).rejects.toBeDefined()
    expect(toast.error).not.toHaveBeenCalled()
    expect(localStorage.getItem('auth_token')).toBe('t')
  })
})

function fail401(): AxiosAdapter {
  return (config: InternalAxiosRequestConfig) =>
    Promise.reject({
      isAxiosError: true, config, response: { status: 401, data: { message: 'Unauthenticated.' }, headers: {}, config, statusText: 'Unauthorized' },
    })
}

describe('axios 401 handling', () => {
  beforeEach(() => {
    localStorage.clear()
    Object.defineProperty(window, 'location', { value: { href: '/' }, writable: true })
  })

  it('logs out fully when not impersonating', async () => {
    localStorage.setItem('auth_token', 't')
    localStorage.setItem('auth_user', '{}')
    await expect(api.get('/x', { adapter: fail401() })).rejects.toBeDefined()
    expect(localStorage.getItem('auth_token')).toBeNull()
    expect(window.location.href).toBe('/biashara-kidigit')
  })

  it('restores the super admin session when the impersonation token is rejected', async () => {
    localStorage.setItem('auth_token', 'imp-token')
    localStorage.setItem('auth_user', JSON.stringify({ id: 5, role: 'admin', business: { id: 7, name: 'Salon One' } }))
    localStorage.setItem('platform_auth_token', 'sa-token')
    localStorage.setItem('platform_auth_user', JSON.stringify({ id: 9, role: 'super_admin' }))
    await expect(api.get('/x', { adapter: fail401() })).rejects.toBeDefined()
    expect(localStorage.getItem('auth_token')).toBe('sa-token')
    expect(JSON.parse(localStorage.getItem('auth_user') ?? '{}').role).toBe('super_admin')
    expect(localStorage.getItem('platform_auth_token')).toBeNull()
    expect(window.location.href).toBe('/platform/businesses/7')
  })
})

describe('axios stale identity guard', () => {
  const impUser = JSON.stringify({ id: 5, role: 'admin', business: { id: 7, name: 'Salon One' } })
  const saUser = JSON.stringify({ id: 9, role: 'super_admin' })

  beforeEach(() => {
    localStorage.clear()
    Object.defineProperty(window, 'location', { value: { href: '/' }, writable: true })
  })

  function impersonating() {
    localStorage.setItem('auth_token', 'imp-token')
    localStorage.setItem('auth_user', impUser)
    localStorage.setItem('platform_auth_token', 'sa-token')
    localStorage.setItem('platform_auth_user', saUser)
  }

  it('two simultaneous 401s while impersonating leave the super admin signed in', async () => {
    impersonating()
    // Hold both requests until both were sent with the impersonation token, then fail them together.
    const pending: Array<() => void> = []
    const adapter: AxiosAdapter = (config) => new Promise((_, reject) => {
      pending.push(() => reject({ isAxiosError: true, config, response: { status: 401, data: {}, headers: {}, config, statusText: 'Unauthorized' } }))
      if (pending.length === 2) pending.forEach((fail) => fail())
    })
    const results = await Promise.allSettled([api.get('/a', { adapter }), api.get('/b', { adapter })])
    expect(results.every((r) => r.status === 'rejected')).toBe(true)
    expect(localStorage.getItem('auth_token')).toBe('sa-token')
    expect(JSON.parse(localStorage.getItem('auth_user') ?? '{}').role).toBe('super_admin')
    expect(window.location.href).toBe('/platform/businesses/7')
  })

  it('a stale 401 from the impersonation token after Exit does not log the super admin out', async () => {
    localStorage.setItem('auth_token', 'sa-token')
    localStorage.setItem('auth_user', saUser)
    await expect(api.get('/x', { adapter: fail401(), headers: { Authorization: 'Bearer imp-token' } })).rejects.toBeDefined()
    expect(localStorage.getItem('auth_token')).toBe('sa-token')
    expect(window.location.href).toBe('/')
  })

  it('business_inactive while impersonating ends the impersonation and restores the super admin', async () => {
    impersonating()
    const sent: { url?: string; auth?: unknown }[] = []
    const adapter: AxiosAdapter = (config) => {
      sent.push({ url: config.url, auth: config.headers.Authorization })
      if (config.url === '/x') {
        return Promise.reject({ isAxiosError: true, config, response: { status: 403, data: { code: 'business_inactive' }, headers: {}, config, statusText: 'Forbidden' } })
      }
      return Promise.resolve({ data: {}, status: 200, statusText: 'OK', headers: {}, config })
    }
    const original = api.defaults.adapter
    api.defaults.adapter = adapter
    try {
      await expect(api.get('/x')).rejects.toBeDefined()
    } finally {
      api.defaults.adapter = original
    }
    expect(sent[1]).toEqual({ url: '/auth/impersonation/end', auth: 'Bearer imp-token' })
    expect(localStorage.getItem('auth_token')).toBe('sa-token')
    expect(localStorage.getItem('platform_auth_token')).toBeNull()
    expect(window.location.href).toBe('/platform/businesses/7')
  })
})

describe('axios permission_denied toast', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    localStorage.setItem('auth_token', 't')
    localStorage.setItem('auth_user', '{}')
  })

  it('toasts permission_denied once with the server message', async () => {
    const message = 'Your role does not allow this (expenses.record).'
    const deny = fail403({ code: 'permission_denied', permission: 'expenses.record', message })
    await expect(api.post('/x', {}, { adapter: deny })).rejects.toBeDefined()
    await expect(api.post('/x', {}, { adapter: deny })).rejects.toBeDefined()
    await vi.waitFor(() => expect(toast.error).toHaveBeenCalledTimes(2))
    // One fixed id: sonner shows repeats as a single toast.
    expect(toast.error).toHaveBeenNthCalledWith(1, message, { id: 'permission_denied' })
    expect(toast.error).toHaveBeenNthCalledWith(2, message, { id: 'permission_denied' })
    expect(localStorage.getItem('auth_token')).toBe('t')
  })

  it('does not toast permission_denied when the caller shows the message itself', async () => {
    const message = 'Your role does not allow this.'
    const shown = await api.post('/x', {}, { adapter: fail403({ code: 'permission_denied', message }) })
      .catch((err: unknown) => apiErrorMessage(err, 'fallback'))
    expect(shown).toBe(message)
    await new Promise((r) => setTimeout(r, 10))
    expect(toast.error).not.toHaveBeenCalled()
  })
})
