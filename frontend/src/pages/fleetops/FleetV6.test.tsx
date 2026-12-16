import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { fleetReportsApi, type ReportData, type VehicleDashboard } from '@/api/fleetReports'
import { fleetApi } from '@/api/fleet'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import VehicleDashboardPage from './VehicleDashboardPage'
import VehicleReportsPage from './VehicleReportsPage'

vi.mock('@/api/fleetReports', async (orig) => ({
  ...(await orig<typeof import('@/api/fleetReports')>()),
  fleetReportsApi: { dashboard: vi.fn(), report: vi.fn(), download: vi.fn() },
}))
vi.mock('@/api/fleet', async (orig) => ({
  ...(await orig<typeof import('@/api/fleet')>()),
  fleetApi: { listVehicles: vi.fn(), listDrivers: vi.fn() },
}))

const meta = { current_page: 1, last_page: 1, per_page: 50, total: 1 }

/** The stat card label (a <p>), not the chart legend or table header with the same words. */
const card = (label: string) => screen.queryAllByText(label).find(el => el.tagName === 'P') ?? null

const dashboard = (over: Partial<VehicleDashboard> = {}): VehicleDashboard => ({
  period: { from: '2026-12-01', to: '2026-12-15' },
  fleet: { by_status: { available: 1, assigned: 2, maintenance: 0, accident: 0, stolen: 0, disposed: 0, transferred: 0 }, vehicles: 3, active_drivers: 2, without_driver: 1 },
  money: { expected: 300000, collected: 250000, arrears: 50000, pending_amount: 10000 },
  spending: { expenses: 60000 },
  surplus: 190000,
  trend: [
    { month: '2026-07', collected: 0, expenses: 0 }, { month: '2026-08', collected: 0, expenses: 0 },
    { month: '2026-09', collected: 100000, expenses: 20000 }, { month: '2026-10', collected: 200000, expenses: 10000 },
    { month: '2026-11', collected: 280000, expenses: 30000 }, { month: '2026-12', collected: 250000, expenses: 60000 },
  ],
  vehicles: [
    { vehicle: { id: 5, plate_number: 'MC123', status: 'assigned' }, collected: 150000, expenses: 10000, net: 140000, arrears: 0 },
    { vehicle: null, collected: 0, expenses: 5000, net: -5000, arrears: 0 },
  ],
  todo: { reminders_due: 2, open_incidents: 0, pending_payments: 1, pending_suspensions: null },
  ...over,
})

const report: ReportData = {
  title: 'Rent collections', subtitle: 'Approved payments.', period: { from: '2026-12-01', to: '2026-12-15' },
  columns: [{ key: 'date', label: 'Date', type: 'date' }, { key: 'driver', label: 'Driver', type: 'text' }, { key: 'amount', label: 'Amount', type: 'money' }],
  rows: [{ date: '2026-12-14', driver: 'Asha', amount: 20000 }],
  totals: { amount: 20000 },
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  signInVehicle()
  vi.mocked(fleetReportsApi.dashboard).mockResolvedValue({ data: { data: dashboard() } } as never)
  vi.mocked(fleetReportsApi.report).mockResolvedValue({ data: { data: report } } as never)
  vi.mocked(fleetApi.listVehicles).mockResolvedValue({ data: { data: [{ id: 5, plate_number: 'MC123', type: null, make: null, model: null, status: 'assigned', current_driver: null }], meta } } as never)
  vi.mocked(fleetApi.listDrivers).mockResolvedValue({ data: { data: [{ id: 9, full_name: 'Asha' }], meta } } as never)
})

describe('VehicleDashboardPage', () => {
  it('shows money, surplus, the to-do links, the trend and the vehicle table', async () => {
    renderFleet(<VehicleDashboardPage />, '/', '/')
    await screen.findByText('Cash surplus')
    expect(card('Rent collected')!.nextSibling).toHaveTextContent('250,000')
    expect(card('Cash surplus')!.nextSibling).toHaveTextContent('190,000')
    expect(screen.getByRole('link', { name: '1 payments waiting for approval' })).toHaveAttribute('href', '/rent')
    expect(screen.getByRole('link', { name: '2 reminders due' })).toHaveAttribute('href', '/reminders')
    expect(screen.queryByText(/open incidents/)).toBeNull()
    expect(within(screen.getByRole('region', { name: 'Last six months' })).getByText('Dec')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'MC123' })).toHaveAttribute('href', '/fleet/5')
    expect(screen.getByText('Whole business')).toBeInTheDocument()
    expect(screen.getByText('-5,000')).toHaveClass('text-red-600')
  })

  it('hides money when the server leaves it out', async () => {
    vi.mocked(fleetReportsApi.dashboard).mockResolvedValue({ data: { data: dashboard({ money: null, surplus: null, vehicles: null }) } } as never)
    renderFleet(<VehicleDashboardPage />, '/', '/')
    await screen.findByText('Paid by the business')
    expect(card('Expenses')).not.toBeNull()
    expect(card('Rent collected')).toBeNull()
    expect(card('Cash surplus')).toBeNull()
    expect(screen.queryByText('Vehicle performance')).toBeNull()
  })

  it('asks for last month when chosen', async () => {
    renderFleet(<VehicleDashboardPage />, '/', '/')
    await screen.findByText('Cash surplus')
    await userEvent.click(screen.getByRole('button', { name: 'Last month' }))
    await waitFor(() => expect(fleetReportsApi.dashboard).toHaveBeenLastCalledWith(expect.objectContaining({
      from: expect.stringMatching(/-01$/),
    })))
    const last = vi.mocked(fleetReportsApi.dashboard).mock.calls.at(-1)![0]!
    expect(last.to! < last.from!.slice(0, 8) + '32').toBe(true)
  })
})

describe('VehicleReportsPage', () => {
  it('shows the report with totals and downloads Excel and PDF with the filters', async () => {
    vi.mocked(fleetReportsApi.download).mockResolvedValue({ data: new Blob(['x']) } as never)
    URL.createObjectURL = vi.fn(() => 'blob:r')
    URL.revokeObjectURL = vi.fn()
    renderFleet(<VehicleReportsPage />, '/vehicle-reports', '/vehicle-reports')
    const table = await screen.findByRole('region', { name: 'Rent collections' })
    expect(within(table).getByText('Asha')).toBeInTheDocument()
    expect(within(table).getByText('Total')).toBeInTheDocument()
    expect(within(table).getAllByText('20,000')).toHaveLength(2)

    await screen.findByRole('option', { name: 'MC123' })
    await userEvent.selectOptions(screen.getByLabelText('Vehicle'), '5')
    await userEvent.click(screen.getByRole('button', { name: /Excel/ }))
    await waitFor(() => expect(fleetReportsApi.download).toHaveBeenCalledWith('collections', expect.objectContaining({ vehicle_id: 5 }), 'csv'))
    await userEvent.click(screen.getByRole('button', { name: /PDF/ }))
    await waitFor(() => expect(fleetReportsApi.download).toHaveBeenCalledWith('collections', expect.anything(), 'pdf'))
  })

  it('needs a driver for the driver statement', async () => {
    renderFleet(<VehicleReportsPage />, '/vehicle-reports', '/vehicle-reports')
    await screen.findByRole('region', { name: 'Rent collections' })
    await userEvent.selectOptions(screen.getByLabelText('Report'), 'driver-statement')
    expect(screen.getByText('Choose a driver to see their statement.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /Excel/ })).toBeDisabled()
    await screen.findByRole('option', { name: 'Asha' })
    await userEvent.selectOptions(screen.getByLabelText('Driver'), '9')
    await waitFor(() => expect(fleetReportsApi.report).toHaveBeenLastCalledWith('driver-statement', expect.objectContaining({ driver_id: 9 })))
  })

  it('lists only the reports the role may open', async () => {
    signInVehicle(['fleet.view'])
    renderFleet(<VehicleReportsPage />, '/vehicle-reports', '/vehicle-reports')
    const picker = await screen.findByLabelText('Report')
    expect(within(picker).getAllByRole('option').map(o => o.textContent)).toEqual(['Vehicle expenses'])
  })
})
