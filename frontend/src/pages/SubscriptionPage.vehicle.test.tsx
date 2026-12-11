import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import SubscriptionPage from './SubscriptionPage'
import { AuthProvider } from '@/contexts/AuthContext'
import { locationsApi } from '@/api/locations'
import { signInVehicle, vehicleEntitlements } from '@/test/entitlements'

vi.mock('@/api/business', () => ({
  businessApi: {
    subscription: vi.fn(() => Promise.resolve({ data: {
      plan: { code: 'veh_starter', name: 'Starter', business_type: 'vehicle', max_shops: 0, max_vehicles: 5, max_users: 3, max_products: null, sms_per_month: 150 },
      access: { status: 'active', ends_at: '2027-11-25', grace_ends_at: '2027-12-02', days_left: 300 },
      entries: [],
    } })),
  },
}))
vi.mock('@/api/locations', () => ({
  locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })), create: vi.fn() },
}))

describe('SubscriptionPage for a vehicle business', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('never loads shops and shows vehicle usage and plan limits', async () => {
    signInVehicle(undefined, vehicleEntitlements())
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<QueryClientProvider client={qc}><AuthProvider><SubscriptionPage /></AuthProvider></QueryClientProvider>)

    await vi.waitFor(() => expect(screen.getByTestId('plan-name')).toHaveTextContent('Starter'))
    expect(await screen.findByText('Vehicles')).toBeInTheDocument()
    expect(screen.getByText('5')).toBeInTheDocument()
    expect(screen.getByTestId('usage-vehicles')).toHaveTextContent('Vehicles: 2 of 5')
    expect(screen.getByTestId('usage-users')).toHaveTextContent('Users: 1 of 3')
    expect(screen.queryByText('Shops')).toBeNull()
    expect(screen.queryByText('Products')).toBeNull()
    expect(screen.queryByText(/add shop/i)).toBeNull()
    expect(locationsApi.list).not.toHaveBeenCalled()
  })
})
