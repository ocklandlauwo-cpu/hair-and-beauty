import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { ReactNode } from 'react'
import { AuthProvider } from '@/contexts/AuthContext'
import Header from './Header'
import StockPage from '@/pages/StockPage'
import { distributionsApi } from '@/api/distributions'
import { stockApi } from '@/api/stock'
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

describe('Stock Move', () => {
  const rows = [
    { id: 1, product_id: 1, product_name: 'Wig', sku: null, location_id: 1, location_name: 'Main Store', location_type: 'store', current_stock: 5 },
    { id: 1, product_id: 1, product_name: 'Wig', sku: null, location_id: 4, location_name: 'Kariakoo', location_type: 'shop', current_stock: 3 },
  ]
  beforeEach(() => { localStorage.clear(); vi.mocked(stockApi.current).mockResolvedValue({ data: { data: rows } } as never) })

  it('has no Move action without the distribution module', async () => {
    signIn('admin', makeEntitlements({ modules: ['customers'] }))
    wrap(<StockPage />)
    expect(await screen.findAllByText('Wig')).not.toHaveLength(0)
    expect(screen.queryByRole('button', { name: /^move wig/i })).toBeNull()
  })

  it('locks Move out of a shop without branch_transfers, store moves stay available', async () => {
    signIn('admin', makeEntitlements({ features: [], locked: { branch_transfers: 'Business' } }))
    wrap(<StockPage />)
    const fromShop = await screen.findByRole('button', { name: 'Move Wig from Kariakoo to a shop' })
    expect(fromShop).toBeDisabled()
    expect(fromShop).toHaveAttribute('title', 'Available on Business plan — contact Biashara Kidigit')
    expect(screen.getByRole('button', { name: 'Move Wig from Main Store to a shop' })).toBeEnabled()
  })

  it('allows Move out of a shop with branch_transfers', async () => {
    signIn('admin', makeEntitlements())
    wrap(<StockPage />)
    expect(await screen.findByRole('button', { name: 'Move Wig from Kariakoo to a shop' })).toBeEnabled()
  })
})
