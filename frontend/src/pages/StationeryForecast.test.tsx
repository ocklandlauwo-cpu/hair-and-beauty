import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { purchasesApi, type ForecastRow } from '@/api/purchases'
import { makeEntitlements, signIn } from '@/test/entitlements'
import PurchasesPage from './PurchasesPage'

vi.mock('@/api/locations', () => ({ locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 4, name: 'Shop', type: 'shop', is_active: true }] } })) } }))

const base: ForecastRow = {
  product_id: 9, product_name: 'A4 Paper', category_name: 'Paper', latest_cost: '20', avg_daily_sales: '1.00',
  measure: 'piece', current_stock: '40', projected_need: 240, suggested_purchase_qty: 500,
}

async function open(rows: ForecastRow[]) {
  vi.spyOn(purchasesApi, 'list').mockResolvedValue({ data: { data: [], meta: { current_page: 1, last_page: 1, per_page: 50, total: 0 } } } as never)
  vi.spyOn(purchasesApi, 'forecast').mockResolvedValue({ data: { data: rows } } as never)
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter><PurchasesPage /></MemoryRouter></AuthProvider></QueryClientProvider>)
  const user = userEvent.setup()
  await user.click(screen.getByRole('button', { name: /forecast/i }))
  const select = (await screen.findAllByRole('combobox'))[0]
  await within(select).findByRole('option', { name: 'Shop' })
  await user.selectOptions(select, '4')
  return screen.findByRole('table')
}

beforeEach(() => { localStorage.clear(); vi.restoreAllMocks() })

describe('Purchase forecast', () => {
  it('shows stationery use per day with its parts, days left, and the amount in packs', async () => {
    signIn('admin', makeEntitlements(), { business_type: 'stationery' })
    const table = await open([{ ...base, daily_services: '2.00', daily_wastage: '1.00', avg_daily_use: '4.00', days_left: 3, pack_name: 'Ream', pack_size: 500, packs_to_buy: 1 }])
    expect(within(table).getByText('Used per Day')).toBeInTheDocument()
    expect(within(table).getByText('Days Left')).toBeInTheDocument()
    expect(within(table).getByText('sold 1.00 · services 2.00 · wasted 1.00')).toBeInTheDocument()
    expect(within(table).getByText('3')).toHaveClass('text-red-600')
    expect(within(table).getByText(/1 Ream/)).toHaveTextContent('1 Ream (500)')
  })

  it('keeps the retail forecast as it was', async () => {
    signIn('admin', makeEntitlements())
    const table = await open([base])
    expect(within(table).getByText('Avg Daily Sales')).toBeInTheDocument()
    expect(within(table).queryByText('Days Left')).toBeNull()
  })
})
