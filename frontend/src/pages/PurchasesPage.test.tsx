import { it, expect } from 'vitest'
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
