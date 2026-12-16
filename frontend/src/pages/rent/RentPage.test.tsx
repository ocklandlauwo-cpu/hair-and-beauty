import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { rentApi, type RentListResponse } from '@/api/rent'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import RentPage from './RentPage'

vi.mock('@/api/rent', async (orig) => ({
  ...(await orig<typeof import('@/api/rent')>()),
  rentApi: { listAgreements: vi.fn(), createAgreement: vi.fn(), recordPayment: vi.fn(), listPayments: vi.fn(), approvePayment: vi.fn(), rejectPayment: vi.fn(), smsUsage: vi.fn() },
}))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn() },
}))

const list: RentListResponse = {
  data: [
    {
      id: 1, status: 'active', starts_on: '2026-12-01', ends_on: null,
      driver: { id: 10, full_name: 'Asha Juma', phone: '255711000001' }, vehicle: { id: 5, plate_number: 'MC123ABC' },
      current_term: { amount: 70000, frequency: 'weekly', due_weekday: 6, grace_days: 0 },
      due_to_date: 140000, paid: 70000, arrears: 70000, ahead: 0, days_overdue: 3, pending: 0, pending_count: 0, kind: 'rent', contract: null,
    },
    {
      id: 2, status: 'ended', starts_on: '2026-10-01', ends_on: '2026-11-01',
      driver: { id: 11, full_name: 'Baraka', phone: null }, vehicle: { id: 6, plate_number: 'T999' },
      current_term: { amount: 15000, frequency: 'daily', due_weekday: null, grace_days: 0 },
      due_to_date: 15000, paid: 15000, arrears: 0, ahead: 0, days_overdue: 0, pending: 0, pending_count: 0, kind: 'rent', contract: null,
    },
  ],
  totals: { arrears: 70000, ahead: 0, arrears_from_ended: 0, drivers_behind: 1, pending_amount: 0, pending_count: 0, pending_suspensions: 0 },
  without_agreement: [{ assignment_id: 77, vehicle: { id: 7, plate_number: 'MC777' }, driver: { id: 12, full_name: 'Chausiku' }, starts_on: '2026-12-10' }],
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  signInVehicle()
  vi.mocked(rentApi.listAgreements).mockResolvedValue({ data: list } as never)
  vi.mocked(rentApi.listPayments).mockResolvedValue({ data: { data: [], meta: { current_page: 1, last_page: 1, per_page: 50, total: 0 } } } as never)
  vi.mocked(rentApi.smsUsage).mockResolvedValue({ data: { data: { left: 57, enabled: true } } } as never)
  vi.mocked(paymentMethodsApi.list).mockResolvedValue({ data: { data: [
    { id: 1, code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 1 },
    { id: 2, code: 'tigo', name: 'Tigo', type: 'mobile_money', is_active: false, sort_order: 2 },
  ] } } as never)
})

const render = () => renderFleet(<RentPage />, '/rent', '/rent')

describe('RentPage', () => {
  it('renders rent, formatted money, red arrears and the Ended badge', async () => {
    render()
    const row = (await screen.findByText('Asha Juma')).closest('tr')!
    expect(within(row).getByText('70,000 / week (Sat)')).toBeInTheDocument()
    expect(within(row).getByText('140,000')).toBeInTheDocument()
    expect(within(row).getAllByText('70,000').some(el => el.className.includes('text-red-600'))).toBe(true)
    const ended = screen.getByText('Baraka').closest('tr')!
    expect(within(ended).getByText('15,000 / day')).toBeInTheDocument()
    expect(within(ended).getByText('Ended')).toBeInTheDocument()
    expect(screen.getByText('Asha Juma').closest('a')).toHaveAttribute('href', '/rent/1')
    expect(screen.getByText('Drivers behind').nextSibling).toHaveTextContent('1')
  })

  it('asks the API for behind=1 when "Behind only" is ticked', async () => {
    render()
    await screen.findByText('Asha Juma')
    await userEvent.click(screen.getByLabelText('Behind only'))
    await waitFor(() => expect(rentApi.listAgreements).toHaveBeenLastCalledWith(expect.objectContaining({ behind: 1 })))
  })

  it('adds an agreement from the banner with the right body', async () => {
    vi.mocked(rentApi.createAgreement).mockResolvedValue({ data: { data: {} } } as never)
    render()
    expect(await screen.findByText('1 assignment has no rent agreement')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Add agreement' }))
    await userEvent.type(screen.getByLabelText('Rent amount (TZS)'), '70000')
    await userEvent.selectOptions(screen.getByLabelText('Due day'), '6')
    await userEvent.type(screen.getByLabelText('Deposit (TZS)'), '100000')
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Add agreement' }))
    await waitFor(() => expect(rentApi.createAgreement).toHaveBeenCalledWith({
      vehicle_assignment_id: 77, starts_on: '2026-12-10', frequency: 'weekly', amount: 70000, due_weekday: 6, grace_days: 0, deposit_amount: 100000, notes: null,
    }))
  })

  it('records a payment with a trimmed reference and only active methods', async () => {
    vi.mocked(rentApi.recordPayment).mockResolvedValue({ data: { data: {} } } as never)
    render()
    await screen.findByText('Asha Juma')
    await userEvent.click(within(screen.getByText('Asha Juma').closest('tr')!).getByRole('button', { name: 'Record payment' }))
    await screen.findByRole('option', { name: 'Cash' })
    expect(screen.queryByRole('option', { name: 'Tigo' })).toBeNull()
    await userEvent.type(screen.getByLabelText('Amount (TZS)'), '70000')
    await userEvent.selectOptions(screen.getByLabelText('Payment method'), 'cash')
    await userEvent.type(screen.getByLabelText('Reference (optional)'), '  MP  123 ')
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Record payment' }))
    await waitFor(() => expect(rentApi.recordPayment).toHaveBeenCalledWith(expect.objectContaining({
      rental_agreement_id: 1, amount: 70000, payment_method: 'cash', reference: 'MP 123',
    })))
  })

  it('shows the approval queue to an approver; Approve and Reject (with a reason) call the API', async () => {
    const pending = {
      id: 41, rental_agreement_id: 1, driver: { id: 10, full_name: 'Asha Juma' }, vehicle: { id: 5, plate_number: 'MC123ABC' },
      amount: 20000, paid_on: '2026-12-14', payment_method: 'cash', reference: 'MP9', notes: null, recorded_by: { id: 3, name: 'Cashier' },
      status: 'pending', receipt_no: null, approved_by: null, approved_at: null, rejected_by: null, rejected_at: null, reject_reason: null,
      arrears_after: null, credit_after: null, sms: null, voided_at: null, void_reason: null,
    }
    vi.mocked(rentApi.listPayments).mockResolvedValue({ data: { data: [pending], meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 } } } as never)
    vi.mocked(rentApi.approvePayment).mockResolvedValue({ data: { data: { ...pending, status: 'approved', receipt_no: 'RC-000001' }, sms_notice: null } } as never)
    vi.mocked(rentApi.rejectPayment).mockResolvedValue({ data: { data: pending } } as never)
    render()
    const panel = await screen.findByRole('region', { name: 'Waiting for approval' })
    expect(within(panel).getByText(/Waiting for approval \(1 · TZS 20,000\)/)).toBeInTheDocument()
    expect(rentApi.listPayments).toHaveBeenCalledWith({ status: 'pending' })

    await userEvent.click(within(panel).getByRole('button', { name: 'Approve' }))
    await waitFor(() => expect(rentApi.approvePayment).toHaveBeenCalledWith(41))

    await userEvent.click(within(panel).getByRole('button', { name: 'Reject' }))
    await userEvent.click(screen.getByRole('button', { name: 'Reject payment' }))
    expect(await screen.findByText('Say why this payment is rejected.')).toBeInTheDocument()
    await userEvent.type(screen.getByLabelText('Reason'), 'Not received')
    await userEvent.click(screen.getByRole('button', { name: 'Reject payment' }))
    await waitFor(() => expect(rentApi.rejectPayment).toHaveBeenCalledWith(41, 'Not received'))
  })

  it('hides the approval queue from a user who cannot approve', async () => {
    signInVehicle(['fleet.view', 'rent.view', 'payments.record'])
    render()
    await screen.findByText('Asha Juma')
    expect(rentApi.listPayments).not.toHaveBeenCalled()
    expect(screen.queryByRole('region', { name: 'Waiting for approval' })).toBeNull()
  })

  it('shows SMS left and the pending amount under Paid', async () => {
    vi.mocked(rentApi.listAgreements).mockResolvedValue({ data: {
      ...list, data: [{ ...list.data[0], pending: 5000, pending_count: 1 }, list.data[1]],
      totals: { ...list.totals, pending_amount: 5000, pending_count: 1 },
    } } as never)
    render()
    expect(await screen.findByText('SMS left: 57')).toBeInTheDocument()
    expect(await screen.findByText('+5,000 pending')).toBeInTheDocument()
    expect(screen.getByText('Waiting for approval (1)').nextSibling).toHaveTextContent('5,000')
  })

  it('hides Record payment and Add agreement for a rent.view-only role', async () => {
    signInVehicle(['fleet.view', 'rent.view'])
    render()
    await screen.findByText('Asha Juma')
    expect(screen.queryByRole('button', { name: /record payment/i })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Add agreement' })).toBeNull()
  })
})
