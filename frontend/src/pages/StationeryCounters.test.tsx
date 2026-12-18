import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { machineReadingsApi, type MachineReading, type ReadingSheet } from '@/api/machineReadings'
import { makeEntitlements, signIn } from '@/test/entitlements'
import CountersPage from './CountersPage'
import { StationerySection } from './DashboardPage'
import Sidebar from '@/components/layout/Sidebar'

vi.mock('@/api/machineReadings', async (orig) => ({
  ...(await orig<typeof import('@/api/machineReadings')>()),
  machineReadingsApi: { sheet: vi.fn(), save: vi.fn(), review: vi.fn(), setTolerance: vi.fn(), report: vi.fn(), edits: vi.fn() },
}))

const reviewNeeded: MachineReading = {
  id: 5, asset_id: 1, reading_date: '2026-12-18', counter: 'bw', opening: 25000, closing: 25650, internal_use: 20,
  meter_reset: false, note: null, recorded_by_name: 'Asha', reviewed_by_name: null, reviewed_at: null, review_note: null, edits: 0,
  figures: { actual: 650, paid: 600, wastage: 0, internal_use: 20, accounted: 620, unaccounted: 30, page_price: '200.00', value: '6000.00', status: 'needs_review' },
}

function sheet(reading: MachineReading | null, canReview = true): ReadingSheet {
  return {
    date: '2026-12-18', tolerance: 10, can_review: canReview,
    machines: [{ asset_id: 1, code: 'PC-01', name: 'Canon', location_name: 'Shop', counters: [
      { counter: 'bw', label: 'Black & white', suggested_opening: 25000, reading },
    ] }],
  }
}

function wrap(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(machineReadingsApi.save).mockResolvedValue({ data: { data: reviewNeeded } } as never)
  vi.mocked(machineReadingsApi.review).mockResolvedValue({ data: { data: reviewNeeded } } as never)
})

describe('Machine counters page', () => {
  it('pre-fills the opening from the last closing and saves the day\'s reading', async () => {
    vi.mocked(machineReadingsApi.sheet).mockResolvedValue({ data: { data: sheet(null, false) } } as never)
    signIn('seller', makeEntitlements({ modules: [] }), { location_id: 4, business_type: 'stationery', permissions: ['counters.record'] })
    wrap(<CountersPage />)
    const user = userEvent.setup()
    const machine = await screen.findByRole('region', { name: 'PC-01 Canon' })
    expect(within(machine).getByLabelText('Opening')).toHaveValue(25000)
    expect(screen.queryByRole('tab', { name: 'Report' })).toBeNull()
    expect(screen.getByLabelText('Day')).toBeDisabled()
    await user.type(within(machine).getByLabelText('Closing'), '25650')
    await user.clear(within(machine).getByLabelText('Internal use (pages)'))
    await user.type(within(machine).getByLabelText('Internal use (pages)'), '20')
    await user.click(within(machine).getByRole('button', { name: 'Save reading' }))
    expect(await within(machine).findByRole('alert')).toHaveTextContent('internal-use pages')
    await user.type(within(machine).getByLabelText(/^Note/), 'Office forms')
    await user.click(within(machine).getByRole('button', { name: 'Save reading' }))
    await waitFor(() => expect(machineReadingsApi.save).toHaveBeenCalledWith({
      asset_id: 1, reading_date: '2026-12-18', counter: 'bw', opening: 25000, closing: 25650, internal_use: 20, meter_reset: false, note: 'Office forms',
    }))
  })

  it('asks for a note when the opening differs from the last closing', async () => {
    vi.mocked(machineReadingsApi.sheet).mockResolvedValue({ data: { data: sheet(null) } } as never)
    signIn('admin', makeEntitlements({ modules: [] }), { business_type: 'stationery' })
    wrap(<CountersPage />)
    const user = userEvent.setup()
    const machine = await screen.findByRole('region', { name: 'PC-01 Canon' })
    await user.clear(within(machine).getByLabelText('Opening'))
    await user.type(within(machine).getByLabelText('Opening'), '25100')
    await user.click(within(machine).getByRole('button', { name: 'Save reading' }))
    expect(await within(machine).findByRole('alert')).toHaveTextContent('differs from the last closing (25000)')
    expect(machineReadingsApi.save).not.toHaveBeenCalled()
  })

  it('shows the gap and lets the owner mark it reviewed with a note', async () => {
    vi.mocked(machineReadingsApi.sheet).mockResolvedValue({ data: { data: sheet(reviewNeeded) } } as never)
    signIn('admin', makeEntitlements({ modules: [] }), { business_type: 'stationery' })
    wrap(<CountersPage />)
    const user = userEvent.setup()
    const machine = await screen.findByRole('region', { name: 'PC-01 Canon' })
    expect(within(machine).getByText('Needs review')).toBeInTheDocument()
    expect(within(machine).getByText('Unaccounted').nextSibling).toHaveTextContent('30')
    expect(within(machine).getByText('TZS 6,000')).toBeInTheDocument()
    const button = within(machine).getByRole('button', { name: 'Mark reviewed' })
    expect(button).toBeDisabled()
    await user.type(within(machine).getByLabelText('Review note for Black & white'), 'Test prints after repair')
    await user.click(button)
    await waitFor(() => expect(machineReadingsApi.review).toHaveBeenCalledWith(5, 'Test prints after repair'))
    expect(screen.getByRole('tab', { name: 'Report' })).toBeInTheDocument()
  })
})

describe('Corrections', () => {
  it('shows the owner how a reading was changed', async () => {
    vi.mocked(machineReadingsApi.sheet).mockResolvedValue({ data: { data: sheet({ ...reviewNeeded, edits: 1 }) } } as never)
    vi.mocked(machineReadingsApi.edits).mockResolvedValue({ data: { data: [
      { changed_by_name: 'Asha', changed_at: '2026-12-18T17:05:00+03:00', before: { closing: 25700, internal_use: 0 }, after: { closing: 25650, internal_use: 20 } },
    ] } } as never)
    signIn('admin', makeEntitlements({ modules: [] }), { business_type: 'stationery' })
    wrap(<CountersPage />)
    const user = userEvent.setup()
    const machine = await screen.findByRole('region', { name: 'PC-01 Canon' })
    await user.click(within(machine).getByRole('button', { name: 'Edited 1×' }))
    expect(await within(machine).findByRole('list', { name: 'Corrections' })).toHaveTextContent('Asha: closing 25700 → 25650; internal use 0 → 20')
  })
})

describe('Counters on the dashboard and menu', () => {
  it('shows today\'s unaccounted pages and readings to review', () => {
    render(<StationerySection data={{
      today: { products: '0', services: '0' }, this_month: { products: '0', services: '0' }, services_by_activity_month: [],
      counters: { today_unaccounted_pages: 40, today_value: '8000.00', needs_review: 2 },
    }} />)
    expect(screen.getByText('Unaccounted Pages Today').nextSibling).toHaveTextContent('40')
    expect(screen.getByText('Readings to Review').nextSibling).toHaveTextContent('2')
  })

  it('shows Machine Counters to a stationery seller with the permission', () => {
    signIn('seller', makeEntitlements({ modules: [] }), { location_id: 4, business_type: 'stationery', permissions: ['counters.record'] })
    wrap(<Sidebar isOpen onClose={() => {}} />)
    expect(screen.getByRole('link', { name: 'Machine Counters' })).toHaveAttribute('href', '/counters')
  })

  it('hides it from a retail admin', () => {
    signIn('admin', makeEntitlements(), { business_type: 'retail' })
    wrap(<Sidebar isOpen onClose={() => {}} />)
    expect(screen.queryByRole('link', { name: 'Machine Counters' })).toBeNull()
  })
})
