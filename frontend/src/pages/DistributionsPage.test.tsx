import { it, expect, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { distributionsApi } from '@/api/distributions'
import { makeEntitlements, signIn } from '@/test/entitlements'
import DistributionsPage from './DistributionsPage'

it('distributions page renders heading', () => {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter><DistributionsPage /></MemoryRouter></AuthProvider></QueryClientProvider>)
  expect(screen.getByRole('heading', { name: /distributions/i })).toBeInTheDocument()
})

it('shows sent and received quantities per measure', async () => {
  localStorage.clear()
  signIn('admin', makeEntitlements())
  const dist = {
    id: 4, from_location_id: 1, to_location_id: 2, to_location_name: 'Shop A', distributed_by: 1, confirmed_by: 2,
    status: 'discrepancy', distributed_at: '2026-12-08T08:00:00Z', confirmed_at: '2026-12-08T09:00:00Z', notes: null,
  }
  vi.spyOn(distributionsApi, 'list').mockResolvedValue({ data: { data: [dist], meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 } } } as never)
  vi.spyOn(distributionsApi, 'show').mockResolvedValue({ data: { data: { ...dist, items: [
    { id: 1, product_id: 1, product_name: 'Braids', measure: 'piece', quantity_sent: '3.000', quantity_received: '3.000' },
    { id: 2, product_id: 2, product_name: 'Rice', measure: 'kg', quantity_sent: '2.750', quantity_received: '2.500' },
  ] } } } as never)

  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter><DistributionsPage /></MemoryRouter></AuthProvider></QueryClientProvider>)
  await userEvent.setup().click(await screen.findByText('#4'))

  expect(await screen.findByText('2.75 kg')).toBeInTheDocument()
  expect(screen.getByText('2.5 kg')).toHaveClass('text-red-600')
  expect(screen.getAllByText('3')).toHaveLength(2)
  expect(screen.queryByText('3.000')).not.toBeInTheDocument()
})
