import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import { AuthProvider } from '@/contexts/AuthContext'
import { appRoutes } from '@/router'
import { makeEntitlements, signIn, signInVehicle } from '@/test/entitlements'

// Whole-app routing: pages that load data must never hit the network here.
vi.mock('@/lib/axios', () => ({
  default: { get: vi.fn(() => new Promise(() => {})), post: vi.fn(() => new Promise(() => {})), interceptors: { request: { use: vi.fn() }, response: { use: vi.fn() } } },
}))
vi.mock('@/hooks/useIdleTimer', () => ({ useIdleTimer: vi.fn().mockReturnValue({ reset: vi.fn() }) }))
vi.mock('@/pages/DashboardPage', () => ({ default: () => <p>Retail dashboard</p> }))
vi.mock('@/pages/StockPage', () => ({ default: () => <p>Stock screen</p> }))

function visit(path: string) {
  const router = createMemoryRouter(appRoutes, { initialEntries: [path] })
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={qc}><AuthProvider><RouterProvider router={router} /></AuthProvider></QueryClientProvider>)
  return router
}

describe('BusinessTypeRoute', () => {
  beforeEach(() => localStorage.clear())

  it('sends a vehicle user visiting /stock to the vehicle dashboard', async () => {
    signInVehicle()
    const router = visit('/stock')
    expect(await screen.findByRole('heading', { name: 'Dashboard' })).toBeInTheDocument()
    expect(router.state.location.pathname).toBe('/')
    expect(screen.queryByText('Stock screen')).toBeNull()
  })

  it('shows a vehicle user the vehicle dashboard at /', async () => {
    signInVehicle()
    const router = visit('/')
    expect(await screen.findByRole('heading', { name: 'Dashboard' })).toBeInTheDocument()
    expect(router.state.location.pathname).toBe('/')
  })

  it('sends a retail user visiting /fleet to the dashboard', async () => {
    signIn('admin', makeEntitlements())
    const router = visit('/fleet')
    expect(await screen.findByText('Retail dashboard')).toBeInTheDocument()
    expect(router.state.location.pathname).toBe('/')
  })

  it('keeps the shared screens open to a vehicle business', async () => {
    signInVehicle()
    const router = visit('/roles')
    expect(router.state.location.pathname).toBe('/roles')
  })

  it('shows a notice, not a redirect loop, to a vehicle user with no screens', async () => {
    signInVehicle([])
    visit('/fleet')
    expect(await screen.findByText(/no screens yet/i)).toBeInTheDocument()
  })

  it('lets a vehicle user without fleet.view bounce off /fleet', async () => {
    signInVehicle(['users.manage'])
    const router = visit('/fleet')
    await vi.waitFor(() => expect(router.state.location.pathname).toBe('/users'))
  })
})
