import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { rentApi } from '@/api/rent'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { signInVehicle } from '@/test/entitlements'
import { axiosError, renderFleet } from '@/test/fleetTestUtils'
import RecordPaymentDialog, { WAITS_FOR_APPROVAL } from './RecordPaymentDialog'

vi.mock('@/api/rent', async (orig) => ({
  ...(await orig<typeof import('@/api/rent')>()),
  rentApi: { listAgreements: vi.fn(), recordPayment: vi.fn() },
}))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn() },
}))

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  signInVehicle()
  vi.mocked(paymentMethodsApi.list).mockResolvedValue({ data: { data: [{ id: 1, code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 1 }] } } as never)
})

describe('RecordPaymentDialog', () => {
  it('shows the duplicate-reference error on the reference field', async () => {
    vi.mocked(rentApi.recordPayment).mockRejectedValue(axiosError(422, { message: 'x', errors: { reference: ['This reference has already been recorded.'] } }))
    renderFleet(<RecordPaymentDialog agreementId={3} onClose={() => {}} />)
    await screen.findByRole('option', { name: 'Cash' })
    await userEvent.type(screen.getByLabelText('Amount (TZS)'), '5000')
    await userEvent.selectOptions(screen.getByLabelText('Payment method'), 'cash')
    await userEvent.type(screen.getByLabelText('Reference (optional)'), 'abc 123')
    await userEvent.click(screen.getByRole('button', { name: 'Record payment' }))
    expect(await screen.findByText('This reference has already been recorded.')).toBeInTheDocument()
  })

  it('lets the user pick the agreement by driver or plate when none is given', async () => {
    vi.mocked(rentApi.listAgreements).mockResolvedValue({ data: { data: [
      { id: 1, status: 'active', driver: { id: 1, full_name: 'Asha', phone: null }, vehicle: { id: 1, plate_number: 'MC1' }, arrears: 0 },
      { id: 2, status: 'ended', driver: { id: 2, full_name: 'Baraka', phone: null }, vehicle: { id: 2, plate_number: 'T9' }, arrears: 5000 },
    ], totals: {}, without_agreement: [] } } as never)
    renderFleet(<RecordPaymentDialog onClose={() => {}} />)
    expect(await screen.findByRole('option', { name: /Baraka · T9 \(ended\) · owes 5,000/ })).toBeInTheDocument()
    await userEvent.type(screen.getByLabelText('Find driver or plate'), 'mc')
    expect(screen.queryByRole('option', { name: /Baraka/ })).toBeNull()
    expect(screen.getByRole('option', { name: /Asha · MC1/ })).toBeInTheDocument()
  })

  it('warns a user who cannot approve that the payment will wait', async () => {
    signInVehicle(['rent.view', 'payments.record'])
    renderFleet(<RecordPaymentDialog agreementId={3} onClose={() => {}} />)
    expect(await screen.findByText(WAITS_FOR_APPROVAL)).toBeInTheDocument()
  })

  it('does not warn an approver', async () => {
    renderFleet(<RecordPaymentDialog agreementId={3} onClose={() => {}} />)
    await screen.findByLabelText('Amount (TZS)')
    expect(screen.queryByText(WAITS_FOR_APPROVAL)).toBeNull()
  })

  it('does not allow a date after today', async () => {
    renderFleet(<RecordPaymentDialog agreementId={3} onClose={() => {}} />)
    const date = await screen.findByLabelText('Paid on')
    expect(date).toHaveAttribute('max', (date as HTMLInputElement).value)
  })
})
