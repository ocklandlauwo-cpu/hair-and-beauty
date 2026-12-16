import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import { portalApi, readSession, saveSession, type PortalAgreement } from './portalApi'
import { PortalHome, PortalLayout, PortalLogin, PortalPayments, PortalRequests, PortalSchedule } from './PortalPages'

vi.mock('./portalApi', async (orig) => ({
  ...(await orig<typeof import('./portalApi')>()),
  portalApi: {
    login: vi.fn(), logout: vi.fn(), me: vi.fn(), overview: vi.fn(), schedule: vi.fn(), payments: vi.fn(),
    receipt: vi.fn(), requests: vi.fn(), requestPause: vi.fn(), reportIncident: vi.fn(),
  },
}))

const agreement: PortalAgreement = {
  id: 4, status: 'active', starts_on: '2026-12-01', ends_on: null, vehicle: { plate_number: 'MC123' },
  rent: { amount: 10000, frequency: 'daily', due_weekday: null },
  totals: { due_to_date: 150000, paid: 120000, arrears: 30000, credit: 0, days_overdue: 3, oldest_unpaid_due_on: '2026-12-12' },
  next_due: { due_on: '2026-12-16', amount: 10000, paid: 0 }, pending: { amount: 5000, count: 1 },
}

function visit(path: string) {
  const routes = [{
    path: '/driver/:slug',
    children: [
      { index: true, element: <PortalLogin /> },
      { element: <PortalLayout />, children: [
        { path: 'home', element: <PortalHome /> }, { path: 'schedule', element: <PortalSchedule /> },
        { path: 'payments', element: <PortalPayments /> }, { path: 'requests', element: <PortalRequests /> },
      ] },
    ],
  }]
  const router = createMemoryRouter(routes, { initialEntries: [path] })
  render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><RouterProvider router={router} /></QueryClientProvider>)
  return router
}

function signedIn() {
  saveSession({ token: 'tok', slug: 'fleet-a', driver: { id: 9, full_name: 'Asha Juma' }, business: { name: 'Fleet A', logo_url: null, slug: 'fleet-a' } })
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  vi.mocked(portalApi.overview).mockResolvedValue({ data: { data: [agreement] } } as never)
  vi.mocked(portalApi.me).mockResolvedValue({ data: { data: { driver: { id: 9, full_name: 'Asha Juma', phone: '255712000001' }, business: { name: 'Fleet A', logo_url: null, slug: 'fleet-a' }, writable: true } } } as never)
  vi.mocked(portalApi.requests).mockResolvedValue({ data: { data: { suspensions: [], incidents: [] } } } as never)
})

describe('Driver portal', () => {
  it('signs in with phone and PIN for this business and opens Home', async () => {
    vi.mocked(portalApi.login).mockResolvedValue({ data: { data: { token: 'tok', driver: { id: 9, full_name: 'Asha Juma' }, business: { name: 'Fleet A', logo_url: null, slug: 'fleet-a' } } } } as never)
    const router = visit('/driver/fleet-a')
    await userEvent.type(screen.getByLabelText('Namba ya simu'), '0712 000 001')
    await userEvent.type(screen.getByLabelText('PIN (namba 6)'), '123456')
    await userEvent.click(screen.getByRole('button', { name: 'Ingia' }))
    await waitFor(() => expect(portalApi.login).toHaveBeenCalledWith({ business: 'fleet-a', phone: '0712 000 001', pin: '123456' }))
    await waitFor(() => expect(router.state.location.pathname).toBe('/driver/fleet-a/home'))
    expect(readSession()?.token).toBe('tok')
    expect(await screen.findByText('Deni lako')).toBeInTheDocument()
  })

  it('shows the error of a wrong PIN', async () => {
    vi.mocked(portalApi.login).mockRejectedValue(Object.assign(new Error('x'), {
      isAxiosError: true, response: { status: 422, data: { message: 'Wrong phone number or PIN.', errors: { pin: ['Wrong phone number or PIN.'] } } },
    }))
    visit('/driver/fleet-a')
    await userEvent.type(screen.getByLabelText('Namba ya simu'), '1')
    await userEvent.type(screen.getByLabelText('PIN (namba 6)'), '1')
    await userEvent.click(screen.getByRole('button', { name: 'Ingia' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Wrong phone number or PIN.')
  })

  it('sends a signed-out driver to the login page', async () => {
    const router = visit('/driver/fleet-a/home')
    await waitFor(() => expect(router.state.location.pathname).toBe('/driver/fleet-a'))
  })

  it('shows what the driver owes, the next payment and pending payments, and switches to English', async () => {
    signedIn()
    visit('/driver/fleet-a/home')
    const card = await screen.findByRole('region', { name: 'MC123' })
    expect(within(card).getByText('TZS 30,000')).toBeInTheDocument()
    expect(within(card).getByText(/3 siku zimepita/)).toBeInTheDocument()
    expect(within(card).getByText(/2026-12-16/)).toBeInTheDocument()
    expect(within(card).getByText(/TZS 5,000 \(1\)/)).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'English' }))
    expect(await within(card).findByText('You owe')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Payments/ })).toBeInTheDocument()
  })

  it('sends a pause request and an incident report', async () => {
    signedIn()
    vi.mocked(portalApi.requestPause).mockResolvedValue({ data: { data: { id: 1, status: 'pending' } } } as never)
    vi.mocked(portalApi.reportIncident).mockResolvedValue({ data: { data: { id: 2, status: 'open' } } } as never)
    visit('/driver/fleet-a/requests')

    const pause = await screen.findByRole('form', { name: 'Omba kusimamisha kodi' })
    await userEvent.selectOptions(within(pause).getByLabelText('Sababu'), 'illness')
    await userEvent.click(within(pause).getByRole('button', { name: 'Tuma' }))
    await waitFor(() => expect(portalApi.requestPause).toHaveBeenCalledWith(expect.objectContaining({ agreement_id: 4, reason: 'illness' })))
    expect(await screen.findByRole('status')).toHaveTextContent('Ombi limetumwa.')

    const incident = screen.getByRole('form', { name: 'Ripoti tukio' })
    await userEvent.click(within(incident).getByRole('button', { name: 'Tuma' }))
    expect(within(incident).getByRole('alert')).toHaveTextContent('Jaza sehemu hii.')
    await userEvent.selectOptions(within(incident).getByLabelText('Tukio'), 'breakdown')
    await userEvent.type(within(incident).getByLabelText('Nini kilitokea'), 'Engine stopped')
    await userEvent.click(within(incident).getByRole('button', { name: 'Tuma' }))
    await waitFor(() => expect(portalApi.reportIncident).toHaveBeenCalledWith(expect.objectContaining({ type: 'breakdown', description: 'Engine stopped' })))
  })

  it('hides the forms when the business is read-only', async () => {
    signedIn()
    vi.mocked(portalApi.me).mockResolvedValue({ data: { data: { driver: { id: 9, full_name: 'Asha', phone: '1' }, business: { name: 'Fleet A', logo_url: null, slug: 'fleet-a' }, writable: false } } } as never)
    visit('/driver/fleet-a/requests')
    expect(await screen.findByText('Akaunti ya biashara iko katika hali ya kusoma tu.')).toBeInTheDocument()
    expect(screen.queryByRole('form', { name: 'Ripoti tukio' })).toBeNull()
  })

  it('lists payments with a receipt link for approved ones only', async () => {
    signedIn()
    vi.mocked(portalApi.payments).mockResolvedValue({ data: { data: [
      { id: 1, amount: 10000, paid_on: '2026-12-15', method: 'Cash', reference: null, status: 'approved', receipt_no: 'RC-000003', voided: false, vehicle: 'MC123' },
      { id: 2, amount: 5000, paid_on: '2026-12-16', method: 'Cash', reference: null, status: 'pending', receipt_no: null, voided: false, vehicle: 'MC123' },
    ] } } as never)
    visit('/driver/fleet-a/payments')
    expect(await screen.findByRole('button', { name: 'Risiti RC-000003' })).toBeInTheDocument()
    expect(screen.getByText('Inasubiri')).toBeInTheDocument()
    expect(screen.getAllByRole('button', { name: /Risiti/ })).toHaveLength(1)
  })
})
