import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import SubscriptionBanner from './SubscriptionBanner'
import { authApi } from '@/api/auth'
import type { BusinessAccess, Role } from '@/types'

vi.mock('@/api/auth', () => ({ authApi: { me: vi.fn() } }))

const READ_ONLY = 'Read-only: your subscription has expired. You can view and export data. Contact Biashara Kidigit to renew.'

function setup(role: Role, access: BusinessAccess) {
  const user = {
    id: 1, name: 'U', email: 'u@x.com', role, location_id: null, is_active: true,
    business: { id: 1, name: 'B', access }, created_at: '', updated_at: '',
  }
  localStorage.setItem('auth_user', JSON.stringify(user))
  vi.mocked(authApi.me).mockResolvedValue({ data: { data: user } } as never)
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}><AuthProvider><SubscriptionBanner /></AuthProvider></QueryClientProvider>,
  )
}

const access = (o: Partial<BusinessAccess>): BusinessAccess => ({
  status: 'active', ends_at: '2027-01-10', grace_ends_at: '2027-01-17', days_left: 100, ...o,
})

describe('SubscriptionBanner', () => {
  beforeEach(() => localStorage.clear())

  it('shows nothing for an admin far from the end date', async () => {
    const { container } = setup('admin', access({ days_left: 100 }))
    await vi.waitFor(() => expect(authApi.me).toHaveBeenCalled())
    expect(container).toBeEmptyDOMElement()
  })

  it('warns an admin 3 days out in amber', () => {
    setup('admin', access({ days_left: 3 }))
    const el = screen.getByText('Your subscription ends in 3 days.')
    expect(el.closest('[role="status"]')?.className).toMatch(/amber/)
  })

  it('says today on the last day', () => {
    setup('admin', access({ days_left: 0 }))
    expect(screen.getByText('Your subscription ends today.')).toBeInTheDocument()
  })

  it('labels a trial', () => {
    setup('admin', access({ status: 'trial', days_left: 2 }))
    expect(screen.getByText(/Free trial/)).toBeInTheDocument()
  })

  it('does not warn a seller about the upcoming end', async () => {
    const { container } = setup('seller', access({ days_left: 3 }))
    await vi.waitFor(() => expect(authApi.me).toHaveBeenCalled())
    expect(container).toBeEmptyDOMElement()
  })

  it('shows the grace notice to an admin in red', () => {
    setup('admin', access({ status: 'grace', days_left: -2 }))
    const el = screen.getByText('Your subscription ended on 2027-01-10. Access becomes read-only on 2027-01-17.')
    expect(el.closest('[role="status"]')?.className).toMatch(/red/)
  })

  it('does not show the grace notice to a seller', async () => {
    const { container } = setup('seller', access({ status: 'grace', days_left: -2 }))
    await vi.waitFor(() => expect(authApi.me).toHaveBeenCalled())
    expect(container).toBeEmptyDOMElement()
  })

  it.each(['admin', 'seller'] as Role[])('shows the read-only notice to %s', (role) => {
    setup(role, access({ status: 'read_only', days_left: -9 }))
    expect(screen.getByText(READ_ONLY)).toBeInTheDocument()
  })
})
