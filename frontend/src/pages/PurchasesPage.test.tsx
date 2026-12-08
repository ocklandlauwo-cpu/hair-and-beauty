import { it, expect, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import PurchasesPage from './PurchasesPage'
import userEvent from '@testing-library/user-event'
import { makeEntitlements, signIn } from '@/test/entitlements'

it('purchases page renders heading', () => {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter><PurchasesPage /></MemoryRouter></AuthProvider></QueryClientProvider>)
  expect(screen.getByRole('heading', { name: /purchases/i })).toBeInTheDocument()
})

it('shows the upgrade text on the Forecast tab when purchase_forecast is locked', async () => {
  localStorage.clear()
  signIn('admin', makeEntitlements({ features: [], locked: { purchase_forecast: 'Business' } }))
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter><PurchasesPage /></MemoryRouter></AuthProvider></QueryClientProvider>)
  await userEvent.setup().click(screen.getByRole('button', { name: /forecast/i }))
  expect(screen.getByTestId('upgrade-message')).toHaveTextContent('Available on Business plan — contact Biashara Kidigit')
})

it('shows purchase line quantities per measure', async () => {
  const { purchasesApi } = await import('@/api/purchases')
  localStorage.clear()
  signIn('admin', makeEntitlements())
  const purchase = { id: 21, purchased_by: 1, supplier_name: 'Acme', invoice_number: null, purchase_date: '2026-12-08', total_amount: '35000.00' }
  vi.spyOn(purchasesApi, 'list').mockResolvedValue({ data: { data: [purchase], meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 } } } as never)
  vi.spyOn(purchasesApi, 'show').mockResolvedValue({ data: { data: { ...purchase, items: [
    { id: 1, product_id: 1, product_name: 'Braids', measure: 'piece', quantity: '10.000', unit_cost: '2000.00', line_total: '20000.00' },
    { id: 2, product_id: 2, product_name: 'Rice', measure: 'kg', quantity: '7.500', unit_cost: '2000.00', line_total: '15000.00' },
  ] } } } as never)
  vi.spyOn(purchasesApi, 'adjustments').mockResolvedValue({ data: { data: [], products: {} } } as never)

  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter><PurchasesPage /></MemoryRouter></AuthProvider></QueryClientProvider>)
  await userEvent.setup().click(await screen.findByText('#21'))

  expect(await screen.findByText('7.5 kg')).toBeInTheDocument()
  expect(screen.getByText('10')).toBeInTheDocument()
  expect(screen.queryByText('10.000')).not.toBeInTheDocument()
  expect(screen.getByText('15,000')).toBeInTheDocument()
})
