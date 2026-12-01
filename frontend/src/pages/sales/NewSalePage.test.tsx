import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { vi, describe, it, expect, beforeEach } from 'vitest'
import NewSalePage, { computeItem } from './NewSalePage'
import type { Product } from '@/api/products'
import { makeEntitlements, signIn } from '@/test/entitlements'
import { AuthProvider } from '@/contexts/AuthContext'

vi.mock('@/api/products', () => ({
  productsApi: { list: vi.fn().mockResolvedValue({ data: { data: [] } }) },
}))
vi.mock('@/api/clients', () => ({
  clientsApi: { list: vi.fn().mockResolvedValue({ data: { data: [] } }) },
}))

describe('NewSalePage', () => {
  const setup = () => {
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
    return render(
      <MemoryRouter>
        <QueryClientProvider client={qc}>
          <AuthProvider>
            <NewSalePage />
          </AuthProvider>
        </QueryClientProvider>
      </MemoryRouter>
    )
  }

  it('renders heading and client selector', () => {
    setup()
    expect(screen.getByRole('heading', { name: /new sale/i })).toBeInTheDocument()
    expect(screen.getByLabelText(/client/i)).toBeInTheDocument()
  })
})

describe('NewSalePage plan modules', () => {
  const setup = () => {
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
    return render(
      <MemoryRouter>
        <QueryClientProvider client={qc}>
          <AuthProvider>
            <NewSalePage />
          </AuthProvider>
        </QueryClientProvider>
      </MemoryRouter>
    )
  }
  beforeEach(() => localStorage.clear())

  it('shows the client field with the customers module', () => {
    signIn('seller', makeEntitlements(), { location_id: 2 })
    setup()
    expect(screen.getByLabelText(/client/i)).toBeInTheDocument()
  })

  it('hides the client field without the customers module', () => {
    signIn('seller', makeEntitlements({ modules: ['distribution'] }), { location_id: 2 })
    setup()
    expect(screen.queryByLabelText(/client/i)).toBeNull()
  })
})

describe('computeItem', () => {
  const product = { id: 1, name: 'Wig', retail_price: '1000', wholesale_price: '800', wholesale_threshold: 5 } as unknown as Product

  it('uses the wholesale price at the threshold with the wholesale_tier module', () => {
    expect(computeItem(product, 5, true)).toMatchObject({ priceTier: 'wholesale', unitPrice: 800 })
  })

  it('always uses the retail price without the wholesale_tier module', () => {
    expect(computeItem(product, 50, false)).toMatchObject({ priceTier: 'retail', unitPrice: 1000, lineTotal: 50000 })
  })
})
