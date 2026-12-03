import { describe, it, expect, vi } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import SalesReportPage, { reportColumns } from './SalesReportPage'
import { bankApi, type DailySalesRow, type SalesReportMeta } from '@/api/bank'
import { AuthProvider } from '@/contexts/AuthContext'
import { makeEntitlements, signIn } from '@/test/entitlements'

vi.mock('@/api/locations', () => ({ locationsApi: { list: vi.fn().mockResolvedValue({ data: { data: [] } }) } }))
vi.mock('@/api/bank', () => ({ bankApi: { salesReport: vi.fn() } }))

const meta: SalesReportMeta = {
  payment_methods: [
    { code: 'nmb', name: 'NMB Bank', type: 'bank', is_active: true, sort_order: 1 },
    { code: 'airtel', name: 'Airtel', type: 'mobile_money', is_active: true, sort_order: 2 },
    { code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 5 },
  ],
  deposit_channels: [
    { channel: 'nmb', name: 'NMB Bank' }, { channel: 'cash', name: 'Cash' },
    { channel: 'mobile', name: 'Mobile money' }, { channel: 'saloon', name: 'Saloon' },
    { channel: 'crdb', name: 'CRDB' },
  ],
  totals: {
    sales_count: 1, saloon_count: 0,
    methods: { nmb: '7000.00', airtel: '3000.00', cash: '15000.00' },
    by_type: { mobile_money: '3000.00', bank: '7000.00', cash: '15000.00', other: '0.00' },
    saloon: '0.00', total: '25000.00',
  },
}

const row = {
  methods: { nmb: '7000.00', airtel: '3000.00', cash: '15000.00' },
  by_type: { mobile_money: '3000.00', bank: '7000.00', cash: '15000.00', other: '0.00' },
  saloon: '0.00',
} as unknown as DailySalesRow

describe('Sales report columns', () => {
  it('builds columns from the report metadata with current names and deposit channels', () => {
    const cols = reportColumns(meta)
    expect(cols.map(c => c.label)).toEqual(['Airtel', 'Mobile money total', 'NMB Bank', 'Cash', 'Saloon', 'CRDB'])
    expect(cols.map(c => c.channel)).toEqual([null, 'mobile', 'nmb', 'cash', 'saloon', 'crdb'])
    expect(cols.map(c => c.amount(row))).toEqual([3000, 3000, 7000, 15000, 0, 0])
    expect(cols[2].typeLabel).toBe('Bank')
    expect(cols[2].total).toBe(7000)
  })
})

describe('Sales report against the old backend (no meta)', () => {
  it('renders columns from the legacy cash / nmb / mobile keys', async () => {
    localStorage.clear()
    signIn('admin', makeEntitlements())
    vi.mocked(bankApi.salesReport).mockResolvedValue({ data: { data: [{
      sale_date: '2026-12-01', location_id: 2, location_name: 'Kariakoo', sales_count: 3, saloon_count: 0,
      cash: '15000.00', nmb: '7000.00', mobile: '3000.00', saloon: '0.00', total: '25000.00',
      deposits: { cash: null, nmb: null, mobile: null, saloon: null },
    }] } } as never)
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<MemoryRouter><QueryClientProvider client={qc}><AuthProvider><SalesReportPage /></AuthProvider></QueryClientProvider></MemoryRouter>)
    const table = await screen.findByRole('table')
    const headers = within(table).getAllByRole('columnheader').map(h => h.textContent)
    expect(headers).toEqual(['Date', 'Shop', 'Sales', 'Mobile money total', 'NMBBank', 'CashCash', 'Saloon', 'Total'])
    const cells = within(within(table).getAllByRole('row')[1]).getAllByRole('cell').map(c => c.textContent)
    expect(cells.slice(3, 8).map(t => t?.replace(/Verify$/, ''))).toEqual(['TZS 3,000', 'TZS 7,000', 'TZS 15,000', 'TZS 0', 'TZS 25,000'])
    expect(within(table).getAllByRole('button', { name: 'Verify' })).toHaveLength(3)
  })
})
