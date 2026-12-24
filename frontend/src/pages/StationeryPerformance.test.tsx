import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { performanceApi, type PerformanceRow } from '@/api/performance'
import { makeEntitlements, signIn } from '@/test/entitlements'
import PerformancePage from './PerformancePage'
import Sidebar from '@/components/layout/Sidebar'

vi.mock('@/api/performance', () => ({ performanceApi: { get: vi.fn() } }))
vi.mock('@/api/locations', () => ({ locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 4, name: 'Shop', type: 'shop', is_active: true }] } })) } }))

const zero = { sales_count: 0, sales_value: '0.00', service_lines: 0, service_units: 0, orders_completed: 0, orders_value: '0.00', assigned_done: 0, assigned_late: 0,
  wastage_entries: 0, wastage_cost: '0.00', readings: 0, unaccounted_pages: 0, days_present: 0, hours: '0.0' }
const rows: PerformanceRow[] = [
  { user_id: 1, name: 'Asha', role: 'seller', is_active: true, ...zero, sales_count: 2, sales_value: '3000.00', unaccounted_pages: 40, days_present: 1, hours: '8.5' },
  { user_id: 2, name: 'Baraka', role: 'seller', is_active: false, ...zero, sales_count: 5, sales_value: '9000.00', wastage_entries: 1, wastage_cost: '600.00' },
]

function wrap(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(performanceApi.get).mockResolvedValue({ data: { data: {
    period: { from: '2026-12-01', to: '2026-12-24' }, attendance: true, rows,
    totals: { ...zero, sales_count: 7, sales_value: '12000.00', unaccounted_pages: 40, wastage_entries: 1, wastage_cost: '600.00', days_present: 1, hours: '8.5' },
  } } } as never)
})

describe('Employee performance', () => {
  it('lists each employee with totals, and sorts by a column', async () => {
    signIn('admin', makeEntitlements(), { business_type: 'stationery' })
    wrap(<PerformancePage />)
    const user = userEvent.setup()
    const table = await screen.findByRole('table')
    expect(await within(table).findByText('Asha')).toBeInTheDocument()
    expect(within(table).getByText('(inactive)')).toBeInTheDocument()
    expect(within(table).getByText('Total').closest('tr')).toHaveTextContent('12,000')
    expect(within(within(table).getByText('Asha').closest('tr') as HTMLElement).getByText('40')).toHaveClass('text-red-600')

    const names = () => within(table).getAllByRole('row').slice(1, 3).map(r => r.textContent?.slice(0, 5))
    expect(names()).toEqual(['Asha2', 'Barak'])
    await user.click(within(table).getByRole('button', { name: 'Sales' }))
    expect(names()).toEqual(['Barak', 'Asha2'])
  })

  it('hides the attendance columns when they are not included', async () => {
    vi.mocked(performanceApi.get).mockResolvedValue({ data: { data: {
      period: { from: '2026-12-01', to: '2026-12-24' }, attendance: false,
      rows: rows.map(r => ({ ...r, days_present: null, hours: null })), totals: { ...zero, days_present: null, hours: null },
    } } } as never)
    signIn('admin', makeEntitlements(), { business_type: 'stationery' })
    wrap(<PerformancePage />)
    const table = await screen.findByRole('table')
    await within(table).findByText('Asha')
    expect(within(table).queryByRole('button', { name: 'Days present' })).toBeNull()
    expect(within(table).queryByRole('button', { name: 'Hours' })).toBeNull()
    expect(within(table).getByRole('button', { name: 'Unaccounted pages' })).toBeInTheDocument()
  })

  it('locks the Excel download when the plan has no exports', async () => {
    signIn('admin', makeEntitlements({ features: [], locked: { excel_pdf_reports: 'Business' } }), { business_type: 'stationery' })
    wrap(<PerformancePage />)
    await screen.findByText('Asha')
    expect(screen.getByRole('button', { name: /download excel/i })).toBeDisabled()
  })

  it('is in the Report menu for a stationery owner only', async () => {
    signIn('admin', makeEntitlements(), { business_type: 'stationery' })
    const { unmount } = wrap(<Sidebar isOpen onClose={() => {}} />)
    await userEvent.setup().click(screen.getByRole('button', { name: 'Report' }))
    expect(screen.getByRole('link', { name: 'Employee Performance' })).toHaveAttribute('href', '/reports/performance')
    unmount()
    signIn('admin', makeEntitlements(), { business_type: 'retail' })
    wrap(<Sidebar isOpen onClose={() => {}} />)
    await userEvent.setup().click(screen.getByRole('button', { name: 'Report' }))
    expect(screen.queryByRole('link', { name: 'Employee Performance' })).toBeNull()
  })
})
