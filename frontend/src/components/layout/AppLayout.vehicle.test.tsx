import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import { AuthProvider } from '@/contexts/AuthContext'
import api from '@/lib/axios'
import AppLayout from './AppLayout'
import { makeEntitlements, signIn, signInVehicle } from '@/test/entitlements'

vi.mock('@/hooks/useIdleTimer', () => ({ useIdleTimer: vi.fn().mockReturnValue({ reset: vi.fn() }) }))
vi.mock('@/lib/axios', () => ({ default: { get: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))

function setup() {
  const router = createMemoryRouter(
    [{ path: '/', element: <AppLayout />, children: [{ index: true, element: <div>content</div> }] }],
    { initialEntries: ['/'] },
  )
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={qc}><AuthProvider><RouterProvider router={router} /></AuthProvider></QueryClientProvider>)
}

const urls = () => vi.mocked(api.get).mock.calls.map((c) => c[0])

describe('AppLayout for a vehicle business', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('renders no retail bell and requests no retail endpoint', async () => {
    signInVehicle()
    setup()
    expect(await screen.findByText('content')).toBeInTheDocument()
    await new Promise((r) => setTimeout(r, 50))
    expect(screen.queryByLabelText(/low stock/i)).toBeNull()
    expect(screen.queryByLabelText(/pending distributions/i)).toBeNull()
    expect(urls().filter((u) => /stock|distributions|locations/.test(String(u)))).toEqual([])
  })

  it('still polls the low-stock alerts for a retail business', async () => {
    signIn('admin', makeEntitlements())
    setup()
    await vi.waitFor(() => expect(urls().some((u) => String(u).includes('/stock/alerts/low'))).toBe(true))
  })
})
