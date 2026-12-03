import { describe, it, expect, vi, beforeEach } from 'vitest'
import userEvent from '@testing-library/user-event'
import { makeEntitlements, signIn, starterEntitlements } from '@/test/entitlements'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import DashboardPage from './DashboardPage'
import { dashboardApi } from '@/api/dashboard'

// Prevent real API calls — queries will stay in fetching state (isLoading: true) unless a test resolves them
vi.mock('@/api/dashboard', () => ({
  dashboardApi: { get: vi.fn(() => new Promise(() => {})) },
}))
// BankDetailsCard: no real request (jsdom network errors)
vi.mock('@/api/bank', () => ({
  bankApi: { summary: () => new Promise(() => {}) },
}))
vi.mock('@/api/news', () => ({
  newsApi: { list: () => new Promise(() => {}) },
}))

function renderDashboard() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <AuthProvider>
        <MemoryRouter>
          <DashboardPage />
        </MemoryRouter>
      </AuthProvider>
    </QueryClientProvider>
  )
}

describe('DashboardPage', () => {
  it('renders loading state initially', () => {
    renderDashboard()
    expect(screen.getByText(/loading dashboard/i)).toBeInTheDocument()
  })
})

const adminDashboardWithSaloon = {
  role: 'admin',
  sales: { today: '100000.00', today_by_shop: [], this_month: '2000000.00', this_month_by_shop: [] },
  expenses: { this_month: '50000.00', this_month_by_shop: [] },
  profit: { today: '30000.00', today_by_shop: [], this_month: '600000.00', this_month_by_shop: [] },
  asset_value: { total: '1000000.00', by_shop: [] },
  store_asset_value: { total: '500000.00', by_location: [] },
  saloon: {
    sales: { today: '10000.00', today_by_shop: [], this_month: '250000.00', this_month_by_shop: [] },
    profit: { today: '7500.00', today_by_shop: [], this_month: '187500.00', this_month_by_shop: [] },
    expenses: { this_month: '4000.00', this_month_by_shop: [] },
    asset_value: { total: '150000.00', by_shop: [] },
  },
  distributions: { pending: 0 },
  stock: { expiry_alerts: 0, low_stock_alerts: 0 },
  users: { active: 1 },
}

describe('DashboardPage Saloon Center section', () => {
  it('renders a Saloon Center heading and its six cards', async () => {
    vi.mocked(dashboardApi.get).mockResolvedValueOnce({ data: { data: adminDashboardWithSaloon } } as never)

    renderDashboard()

    expect(await screen.findByText(/saloon center/i)).toBeInTheDocument()
    expect(screen.getAllByText(/sales today/i).length).toBeGreaterThan(0)
    expect(screen.getByText('TZS 10,000')).toBeInTheDocument() // saloon sales today
    expect(screen.getByText('TZS 7,500')).toBeInTheDocument()  // saloon profit today (75%)
  })
})

describe('DashboardPage top shops of the month', () => {
  const top = [
    { rank: 1, location_id: 11, name: 'Kariakoo', total: '900000.00' },
    { rank: 2, location_id: 12, name: 'Mbezi', total: '750000.00' },
    { rank: 3, location_id: 13, name: 'Sinza', total: '500000.00' },
    { rank: 4, location_id: 14, name: 'Tegeta', total: '250000.00' },
  ]

  it('shows shops 1st to 4th by accumulated sales under Sales This Month for admins', async () => {
    vi.mocked(dashboardApi.get).mockResolvedValueOnce({
      data: { data: { ...adminDashboardWithSaloon, sales: { ...adminDashboardWithSaloon.sales, top_shops_month: top } } },
    } as never)

    renderDashboard()

    expect(await screen.findByText(/top shops this month/i)).toBeInTheDocument()
    expect(screen.queryByText(/top sellers this month/i)).not.toBeInTheDocument()
    expect(screen.getByText('1st')).toBeInTheDocument()
    expect(screen.getByText('4th')).toBeInTheDocument()
    expect(screen.getByText('Kariakoo')).toBeInTheDocument()
    expect(screen.getByText('TZS 900,000')).toBeInTheDocument()
    expect(screen.getByText('Tegeta')).toBeInTheDocument()
  })

  it('shows the ranking to sellers too', async () => {
    vi.mocked(dashboardApi.get).mockResolvedValueOnce({
      data: {
        data: {
          role: 'seller', sales_today: '0.00', sales_count_today: 0, reconciliation_pending: false,
          low_stock_count: 0, attendance_today: null, top_shops_month: top.slice(0, 2),
        },
      },
    } as never)

    renderDashboard()

    expect(await screen.findByText(/top shops this month/i)).toBeInTheDocument()
    expect(screen.getByText('Mbezi')).toBeInTheDocument()
    expect(screen.getByText('2nd')).toBeInTheDocument()
  })

  it('says so when nobody has sold yet this month', async () => {
    vi.mocked(dashboardApi.get).mockResolvedValueOnce({
      data: { data: { ...adminDashboardWithSaloon, sales: { ...adminDashboardWithSaloon.sales, top_shops_month: [] } } },
    } as never)

    renderDashboard()

    expect(await screen.findByText(/no sales recorded this month yet/i)).toBeInTheDocument()
  })
})

describe('DashboardPage shop picker', () => {
  const shops = [{ id: 4, name: 'Kariakoo' }, { id: 5, name: 'Mbezi' }]
  beforeEach(() => { localStorage.clear(); vi.mocked(dashboardApi.get).mockReset() })

  it('lets an admin without consolidated_dashboard pick one shop at a time (no All shops)', async () => {
    signIn('admin', starterEntitlements({ modules: ['saloon_center'] }))
    vi.mocked(dashboardApi.get).mockResolvedValue({ data: { data: { ...adminDashboardWithSaloon, location_id: 4, shops } } } as never)
    renderDashboard()

    const picker = await screen.findByLabelText(/shop/i, { selector: 'select' })
    expect(picker).toHaveValue('4')
    expect(screen.queryByRole('option', { name: 'All shops' })).toBeNull()
    expect(screen.getByRole('option', { name: 'Mbezi' })).toBeInTheDocument()

    await userEvent.setup().selectOptions(picker, '5')
    await vi.waitFor(() => expect(dashboardApi.get).toHaveBeenLastCalledWith(5))
  })

  it('offers All shops with consolidated_dashboard', async () => {
    signIn('admin', makeEntitlements())
    vi.mocked(dashboardApi.get).mockResolvedValue({ data: { data: { ...adminDashboardWithSaloon, location_id: null, shops } } } as never)
    renderDashboard()

    const picker = await screen.findByLabelText(/shop/i, { selector: 'select' })
    expect(picker).toHaveValue('all')
    expect(screen.getByRole('option', { name: 'All shops' })).toBeInTheDocument()
  })
})

describe('DashboardPage module cards', () => {
  beforeEach(() => { localStorage.clear(); vi.mocked(dashboardApi.get).mockReset() })

  it('shows Pending Distributions and Expiry Alerts with the distribution and expiry_tracking modules', async () => {
    signIn('admin', makeEntitlements())
    vi.mocked(dashboardApi.get).mockResolvedValue({ data: { data: adminDashboardWithSaloon } } as never)
    renderDashboard()
    expect(await screen.findByText('Pending Distributions')).toBeInTheDocument()
    expect(screen.getByText('Expiry Alerts')).toBeInTheDocument()
  })

  it('hides them for an admin without those modules', async () => {
    signIn('admin', makeEntitlements({ modules: ['customers'] }))
    vi.mocked(dashboardApi.get).mockResolvedValue({ data: { data: adminDashboardWithSaloon } } as never)
    renderDashboard()
    expect(await screen.findByText('Low Stock Alerts')).toBeInTheDocument()
    expect(screen.queryByText('Pending Distributions')).toBeNull()
    expect(screen.queryByText('Expiry Alerts')).toBeNull()
  })

  it('hides them for a store keeper without those modules', async () => {
    signIn('store_keeper', makeEntitlements({ modules: [] }))
    vi.mocked(dashboardApi.get).mockResolvedValue({ data: { data: {
      role: 'store_keeper', distributions: { pending: 2, this_week: 1 }, purchases: { this_month_count: 3 },
      stock: { expiry_alerts: 4, low_stock_alerts: 5 },
    } } } as never)
    renderDashboard()
    expect(await screen.findByText('Purchases This Month')).toBeInTheDocument()
    expect(screen.queryByText('Pending Distributions')).toBeNull()
    expect(screen.queryByText('Expiry Alerts')).toBeNull()
  })
})
