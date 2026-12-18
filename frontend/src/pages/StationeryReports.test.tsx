import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { materialUseApi } from '@/api/services'
import { makeEntitlements, signIn } from '@/test/entitlements'
import { StationerySection } from './DashboardPage'
import MaterialUsePage from './MaterialUsePage'
import Sidebar from '@/components/layout/Sidebar'

vi.mock('@/api/services', async (orig) => ({
  ...(await orig<typeof import('@/api/services')>()),
  materialUseApi: { get: vi.fn() },
}))
vi.mock('@/api/locations', () => ({
  locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [{ id: 4, name: 'Shop', type: 'shop', is_active: true }] } })) },
}))

function wrap(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

describe('Stationery dashboard section', () => {
  it('shows products and services apart, and services by activity', () => {
    render(<StationerySection data={{
      today: { products: '1000.00', services: '3000.00' },
      this_month: { products: '25000.00', services: '48000.00' },
      services_by_activity_month: [{ activity: 'lamination', label: 'Lamination', lines: 4, revenue: '12000.00', profit: '9000.00' }],
    }} />)
    const section = screen.getByRole('region', { name: 'Products and services' })
    expect(within(section).getByText('Services Today').nextSibling).toHaveTextContent('3,000')
    expect(within(section).getByText('Products This Month').nextSibling).toHaveTextContent('25,000')
    const row = within(section).getByText('Lamination').closest('tr') as HTMLElement
    expect(within(row).getByText('4')).toBeInTheDocument()
    expect(within(row).getByText(/12,000/)).toBeInTheDocument()
    expect(within(row).getByText(/9,000/)).toBeInTheDocument()
  })

  it('says when no services were sold this month', () => {
    render(<StationerySection data={{ today: { products: '0', services: '0' }, this_month: { products: '0', services: '0' }, services_by_activity_month: [] }} />)
    expect(screen.getByText('No services sold this month.')).toBeInTheDocument()
  })
})

describe('Material Use report', () => {
  it('lists materials by service and by material, with the total cost', async () => {
    vi.mocked(materialUseApi.get).mockResolvedValue({ data: { data: {
      period: { from: '2026-12-01', to: '2026-12-18' },
      rows: [{ service_id: 1, service_name: 'Lamination A4', product_id: 9, product_name: 'A4 Pouch', unit: 'pcs', quantity: '3.000', cost: '750.00' }],
      by_product: [{ product_id: 9, product_name: 'A4 Pouch', unit: 'pcs', quantity: '3.000', cost: '750.00' }],
      total_cost: '750.00',
    } } } as never)
    signIn('admin', makeEntitlements({ modules: [] }), { business_type: 'stationery' })
    wrap(<MaterialUsePage />)
    expect(await screen.findByText('Lamination A4')).toBeInTheDocument()
    expect(screen.getAllByText('3 pcs')).toHaveLength(2)
    expect(screen.getByText(/total material cost/i)).toHaveTextContent('TZS 750')
  })
})

describe('Material Use menu link', () => {
  const open = async () => {
    wrap(<Sidebar isOpen onClose={() => {}} />)
    await userEvent.setup().click(screen.getByRole('button', { name: 'Report' }))
  }

  it('is shown to a stationery admin', async () => {
    signIn('admin', makeEntitlements({ modules: [] }), { business_type: 'stationery' })
    await open()
    expect(screen.getByRole('link', { name: 'Material Use' })).toHaveAttribute('href', '/reports/material-use')
  })

  it('is hidden from a retail admin', async () => {
    signIn('admin', makeEntitlements(), { business_type: 'retail' })
    await open()
    expect(screen.queryByRole('link', { name: 'Material Use' })).toBeNull()
  })
})
