import { it, expect, beforeEach, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { makeEntitlements, signIn } from '@/test/entitlements'
import ReconciliationPage from './ReconciliationPage'

vi.mock('@/api/locations', () => ({ locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  render(
    <QueryClientProvider client={qc}><AuthProvider><MemoryRouter>
      <ReconciliationPage />
    </MemoryRouter></AuthProvider></QueryClientProvider>
  )
}

beforeEach(() => localStorage.clear())

it('reconciliation page renders heading and form', () => {
  signIn('seller', makeEntitlements(), { location_id: 2 })
  renderPage()
  expect(screen.getByRole('heading', { name: /daily reconciliation/i })).toBeInTheDocument()
  expect(screen.getByLabelText(/total sold today/i)).toBeInTheDocument()
})

it('hides the submit form from an admin', () => {
  signIn('admin', makeEntitlements())
  renderPage()
  expect(screen.getByRole('heading', { name: /daily reconciliation/i })).toBeInTheDocument()
  expect(screen.queryByLabelText(/total sold today/i)).toBeNull()
})

it('hides the submit form from a seller-based role without reconciliations.submit', () => {
  signIn('seller', makeEntitlements(), { location_id: 2, permissions: ['sales.record', 'stock.view'] })
  renderPage()
  expect(screen.queryByLabelText(/total sold today/i)).toBeNull()
})
