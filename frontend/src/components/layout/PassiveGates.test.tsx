import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { ReactNode } from 'react'
import { AuthProvider } from '@/contexts/AuthContext'
import Header from './Header'
import StockPage from '@/pages/StockPage'
import { distributionsApi } from '@/api/distributions'
import { makeEntitlements, signIn } from '@/test/entitlements'

// Screens that load data on their own must not call a gated endpoint (each refusal would toast).
vi.mock('@/api/distributions', () => ({ distributionsApi: { pending: vi.fn(() => new Promise(() => {})) } }))
vi.mock('@/api/stock', async (orig) => ({
  ...(await orig<typeof import('@/api/stock')>()),
  stockApi: {
    current: vi.fn(() => new Promise(() => {})),
    lowStockAlerts: vi.fn(() => new Promise(() => {})),
    expiryAlerts: vi.fn(() => new Promise(() => {})),
  },
}))
vi.mock('@/api/locations', () => ({ locationsApi: { list: vi.fn(() => new Promise(() => {})) } }))

function wrap(ui: ReactNode) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

describe('gated background data', () => {
  beforeEach(() => localStorage.clear())

  it('shows the pending distributions bell only with the distribution module', () => {
    signIn('admin', makeEntitlements({ modules: ['customers'] }))
    const first = wrap(<Header onMenuClick={() => {}} />)
    expect(distributionsApi.pending).not.toHaveBeenCalled()
    first.unmount()

    signIn('admin', makeEntitlements())
    wrap(<Header onMenuClick={() => {}} />)
    expect(distributionsApi.pending).toHaveBeenCalled()
  })

  it('hides the Expiry Alerts stock tab without expiry_tracking', () => {
    signIn('admin', makeEntitlements({ modules: ['distribution'] }))
    wrap(<StockPage />)
    expect(screen.queryByRole('button', { name: /expiry alerts/i })).toBeNull()
    expect(screen.getByRole('button', { name: /low stock/i })).toBeInTheDocument()
  })
})
