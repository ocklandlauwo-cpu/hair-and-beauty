import { describe, it, expect, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import StockMovementHistoryPage from './StockMovementHistoryPage'

vi.mock('@/api/stock', async (orig) => {
  const actual = await orig<typeof import('@/api/stock')>()
  return {
    ...actual,
    stockApi: {
      movementsHistory: vi.fn(() => Promise.resolve({
        data: {
          data: [
            { id: 1, movement_type: 'purchase_correction', quantity: '-3.000', created_at: '2026-11-30T10:00:00Z' },
            { id: 2, movement_type: 'brand_new_type', quantity: '2.500', created_at: '2026-11-30T10:00:00Z' },
          ],
          meta: { current_page: 1, last_page: 1, per_page: 50, total: 2, product_name: 'Gel', measure: 'kg', location_name: 'Shop A' },
        },
      })),
    },
  }
})

describe('StockMovementHistoryPage', () => {
  it('renders purchase_correction and unknown movement types without crashing', async () => {
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(
      <QueryClientProvider client={qc}>
        <MemoryRouter initialEntries={['/stock/1/2']}>
          <Routes><Route path="/stock/:productId/:locationId" element={<StockMovementHistoryPage />} /></Routes>
        </MemoryRouter>
      </QueryClientProvider>,
    )
    expect(await screen.findByText('Purchase Correction')).toBeInTheDocument()
    expect(screen.getByText('brand_new_type')).toBeInTheDocument()
    expect(screen.getByText('-3 kg')).toBeInTheDocument()
    expect(screen.getByText('+2.5 kg')).toBeInTheDocument()
  })
})
