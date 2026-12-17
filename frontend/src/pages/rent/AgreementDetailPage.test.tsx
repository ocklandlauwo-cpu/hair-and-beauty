import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { rentApi, type RentAgreementDetail } from '@/api/rent'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { signInVehicle } from '@/test/entitlements'
import { axiosError, renderFleet } from '@/test/fleetTestUtils'
import AgreementDetailPage from './AgreementDetailPage'

vi.mock('@/api/rent', async (orig) => ({
  ...(await orig<typeof import('@/api/rent')>()),
  rentApi: {
    getAgreement: vi.fn(), previewTerms: vi.fn(), changeRent: vi.fn(), correctAgreement: vi.fn(),
    voidPayment: vi.fn(), deleteTerm: vi.fn(), updateAgreement: vi.fn(), recordPayment: vi.fn(), listAgreements: vi.fn(),
    approvePayment: vi.fn(), rejectPayment: vi.fn(), resendPaymentSms: vi.fn(), receiptPdf: vi.fn(), contractPdf: vi.fn(), listContracts: vi.fn(() => Promise.resolve({ data: { data: [] } })), issueContract: vi.fn(), contractVersionPdf: vi.fn(), approveContract: vi.fn(), cancelAgreement: vi.fn(),
    createSuspension: vi.fn(), approveSuspension: vi.fn(), rejectSuspension: vi.fn(), cancelSuspension: vi.fn(), replaceVehicle: vi.fn(),
  },
}))
vi.mock('@/api/fleet', async (orig) => ({
  ...(await orig<typeof import('@/api/fleet')>()),
  fleetApi: { listDocuments: vi.fn(() => Promise.resolve({ data: { data: [] } })), uploadDocument: vi.fn(), deleteDocument: vi.fn(), listVehicles: vi.fn(() => Promise.resolve({ data: { data: [{ id: 8, plate_number: 'MC999', type: null, make: null, model: null, status: 'available', current_driver: null }], meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 } } })) },
}))
vi.mock('@/api/paymentMethods', async (orig) => ({ ...(await orig<typeof import('@/api/paymentMethods')>()), paymentMethodsApi: { list: vi.fn() } }))

function detail(over: Partial<RentAgreementDetail> = {}): RentAgreementDetail {
  return {
    id: 4, status: 'active', starts_on: '2026-11-01', ends_on: null,
    driver: { id: 10, full_name: 'Asha Juma', phone: null }, vehicle: { id: 5, plate_number: 'MC123' },
    current_term: { amount: 70000, frequency: 'weekly', due_weekday: 6, grace_days: 1 },
    due_to_date: 140000, paid: 70000, arrears: 70000, ahead: 0, days_overdue: 4, pending: 0, pending_count: 0, kind: 'rent', contract: null, transfer: null,
    deposit_amount: 100000, notes: null, assignment: { id: 9, starts_on: '2026-11-01', ends_on: null },
    terms: [{ id: 21, effective_from: '2026-11-01', amount: 70000, frequency: 'weekly', due_weekday: 6, grace_days: 1, can_delete: false }],
    corrections: [],
    schedule: [
      { term_id: 21, start: '2026-11-09', end: '2026-11-15', due_on: '2026-11-15', days: 7, paused_days: 7, due: 0, paid: 0, status: 'paused', grace_days: 1 },
      { term_id: 21, start: '2026-11-02', end: '2026-11-08', due_on: '2026-11-08', days: 7, paused_days: 0, due: 70000, paid: 70000, status: 'paid', grace_days: 1 },
    ],
    suspensions: [],
    vehicle_changes: [],
    payments: [{
      id: 31, rental_agreement_id: 4, driver: null, vehicle: null, amount: 70000, paid_on: '2026-11-08', payment_method: 'cash',
      reference: 'MP1', notes: null, recorded_by: null, voided_at: null, void_reason: null,
      status: 'approved', receipt_no: 'RC-000007', approved_by: null, approved_at: '2026-11-08T10:00:00+03:00',
      rejected_by: null, rejected_at: null, reject_reason: null, arrears_after: 0, credit_after: 0, sms: { status: 'sent', error: null },
    }],
    ...over,
  }
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  signInVehicle()
  vi.mocked(rentApi.getAgreement).mockResolvedValue({ data: { data: detail() } } as never)
  vi.mocked(paymentMethodsApi.list).mockResolvedValue({ data: { data: [] } } as never)
})

const render = () => renderFleet(<AgreementDetailPage />, '/rent/4', '/rent/:id')

describe('AgreementDetailPage', () => {
  it('shows totals, links and a paused chip in the schedule', async () => {
    render()
    expect(await screen.findByRole('link', { name: 'Asha Juma' })).toHaveAttribute('href', '/drivers/10')
    expect(screen.getByRole('link', { name: 'MC123' })).toHaveAttribute('href', '/fleet/5')
    expect(screen.getAllByText('Paused').some(el => el.tagName === 'SPAN')).toBe(true) // the chip, not the column header
    expect(screen.getByText('Arrears').nextSibling).toHaveTextContent('70,000')
  })

  it('shows the snapped date before saving a rent change', async () => {
    vi.mocked(rentApi.previewTerms).mockResolvedValue({ data: { data: { effective_from: '2099-01-04' } } } as never)
    vi.mocked(rentApi.changeRent).mockResolvedValue({ data: { data: {} } } as never)
    render()
    await userEvent.click(await screen.findByRole('button', { name: 'Change rent' }))
    const date = screen.getByLabelText('New rent from')
    await userEvent.type(date, '2099-01-03')
    expect(await screen.findByText('Takes effect on 2099-01-04')).toBeInTheDocument()
    expect(rentApi.previewTerms).toHaveBeenLastCalledWith(4, '2099-01-03')
    const amount = screen.getByLabelText('Rent amount (TZS)')
    await userEvent.clear(amount)
    await userEvent.type(amount, '84000')
    await userEvent.click(screen.getByRole('button', { name: 'Save change' }))
    await waitFor(() => expect(rentApi.changeRent).toHaveBeenCalledWith(4, { effective_from: '2099-01-03', frequency: 'weekly', amount: 84000, due_weekday: 6, grace_days: 1 }))
  })

  it('hides Change rent on an ended agreement', async () => {
    vi.mocked(rentApi.getAgreement).mockResolvedValue({ data: { data: detail({ status: 'ended', ends_on: '2026-12-01' }) } } as never)
    render()
    expect(await screen.findByRole('button', { name: 'Correct' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Change rent' })).toBeNull()
  })

  it('corrects sending only the changed fields, with a required reason', async () => {
    vi.mocked(rentApi.correctAgreement).mockResolvedValue({ data: { data: {} } } as never)
    render()
    await userEvent.click(await screen.findByRole('button', { name: 'Correct' }))
    const dialog = screen.getByRole('dialog')
    const amount = within(dialog).getByLabelText('Amount (TZS)')
    await userEvent.clear(amount)
    await userEvent.type(amount, '60000')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save correction' }))
    expect(await within(dialog).findByText('Say why this is being corrected.')).toBeInTheDocument()
    expect(rentApi.correctAgreement).not.toHaveBeenCalled()

    await userEvent.type(within(dialog).getByLabelText('Reason'), 'Agreed 60,000')
    await userEvent.click(within(dialog).getByRole('button', { name: 'Save correction' }))
    await waitFor(() => expect(rentApi.correctAgreement).toHaveBeenCalledWith(4, { reason: 'Agreed 60,000', terms: [{ id: 21, amount: 60000 }] }))
  })

  it('shows the server "Nothing to correct."', async () => {
    vi.mocked(rentApi.correctAgreement).mockRejectedValue(axiosError(422, { message: 'Nothing to correct.', errors: { correction: ['Nothing to correct.'] } }))
    render()
    await userEvent.click(await screen.findByRole('button', { name: 'Correct' }))
    await userEvent.type(screen.getByLabelText('Reason'), 'x')
    await userEvent.click(screen.getByRole('button', { name: 'Save correction' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Nothing to correct.')
  })

  it('voids with a required reason, then strikes the row through', async () => {
    vi.mocked(rentApi.voidPayment).mockResolvedValue({ data: { data: {} } } as never)
    render()
    await userEvent.click(await screen.findByRole('button', { name: 'Void' }))
    await userEvent.click(screen.getByRole('button', { name: 'Void payment' }))
    expect(await screen.findByText('Say why this payment is being voided.')).toBeInTheDocument()
    expect(rentApi.voidPayment).not.toHaveBeenCalled()

    vi.mocked(rentApi.getAgreement).mockResolvedValue({ data: { data: detail({
      payments: [{ ...detail().payments[0], voided_at: '2026-11-09T10:00:00+03:00', void_reason: 'Wrong driver' }],
    }) } } as never)
    await userEvent.type(screen.getByLabelText('Reason'), 'Wrong driver')
    await userEvent.click(screen.getByRole('button', { name: 'Void payment' }))
    await waitFor(() => expect(rentApi.voidPayment).toHaveBeenCalledWith(31, 'Wrong driver'))
    const row = (await screen.findByText('Void: Wrong driver')).closest('tr')!
    expect(row.className).toContain('line-through')
  })

  it('shows status chips, opens the receipt PDF and approves a pending payment', async () => {
    const approved = detail().payments[0]
    const pending = { ...approved, id: 32, status: 'pending' as const, receipt_no: null, approved_at: null, sms: null, reference: 'MP2' }
    vi.mocked(rentApi.getAgreement).mockResolvedValue({ data: { data: detail({ payments: [pending, approved] }) } } as never)
    vi.mocked(rentApi.receiptPdf).mockResolvedValue({ data: new Blob(['%PDF']) } as never)
    vi.mocked(rentApi.approvePayment).mockResolvedValue({ data: { data: { ...approved, id: 32 }, sms_notice: 'The SMS was not sent: SMS is not available for this business.' } } as never)
    const tab = { location: { href: '' }, close: vi.fn() }
    vi.spyOn(window, 'open').mockReturnValue(tab as never)
    URL.createObjectURL = vi.fn(() => 'blob:receipt')
    URL.revokeObjectURL = vi.fn()
    render()

    const approvedRow = (await screen.findByText('MP1')).closest('tr')!
    expect(within(approvedRow).getByText('Approved')).toBeInTheDocument()
    expect(within(approvedRow).getByText('Sent')).toBeInTheDocument()
    await userEvent.click(within(approvedRow).getByRole('button', { name: 'RC-000007' }))
    await waitFor(() => expect(rentApi.receiptPdf).toHaveBeenCalledWith(31))
    await waitFor(() => expect(tab.location.href).toBe('blob:receipt'))

    const pendingRow = screen.getByText('MP2').closest('tr')!
    expect(within(pendingRow).getByText('Pending')).toBeInTheDocument()
    await userEvent.click(within(pendingRow).getByRole('button', { name: 'Approve' }))
    await waitFor(() => expect(rentApi.approvePayment).toHaveBeenCalledWith(32))
  })

  it('marks a rejected payment and offers no actions on it', async () => {
    const rejected = { ...detail().payments[0], status: 'rejected' as const, receipt_no: null, sms: null, reject_reason: 'Not received' }
    vi.mocked(rentApi.getAgreement).mockResolvedValue({ data: { data: detail({ payments: [rejected] }) } } as never)
    render()
    const row = (await screen.findByText('Rejected: Not received')).closest('tr')!
    expect(within(row).getByText('Rejected')).toBeInTheDocument()
    expect(row.className).toContain('line-through')
    expect(within(row).queryByRole('button')).toBeNull()
  })

  it('pauses rent with a reason and dates', async () => {
    vi.mocked(rentApi.createSuspension).mockResolvedValue({ data: { data: { status: 'approved' } } } as never)
    render()
    await userEvent.click(await screen.findByRole('button', { name: 'Pause rent' }))
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Pause rent' }))
    expect(await screen.findByText('Choose a reason.')).toBeInTheDocument()
    await userEvent.selectOptions(screen.getByLabelText('Reason'), 'illness')
    const from = screen.getByLabelText('First day')
    await userEvent.clear(from)
    await userEvent.type(from, '2026-11-10')
    const to = screen.getByLabelText('Last day')
    await userEvent.clear(to)
    await userEvent.type(to, '2026-11-12')
    await userEvent.type(screen.getByLabelText('Notes or evidence (optional)'), 'Hospital')
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Pause rent' }))
    await waitFor(() => expect(rentApi.createSuspension).toHaveBeenCalledWith(4, { reason: 'illness', starts_on: '2026-11-10', ends_on: '2026-11-12', notes: 'Hospital' }))
  })

  it('lists suspensions and approves a pending one', async () => {
    vi.mocked(rentApi.getAgreement).mockResolvedValue({ data: { data: detail({ suspensions: [{
      id: 5, rental_agreement_id: 4, reason: 'breakdown', starts_on: '2026-11-10', ends_on: '2026-11-12', days: 3, notes: 'Clutch',
      status: 'pending', requested_by: { id: 2, name: 'Cashier' }, decided_by: null, decided_at: null, decision_note: null,
      cancelled_by: null, cancelled_at: null, cancel_reason: null, created_at: null,
    }] }) } } as never)
    vi.mocked(rentApi.approveSuspension).mockResolvedValue({ data: { data: {} } } as never)
    render()
    const row = (await screen.findByText('2026-11-10 – 2026-11-12 (3)')).closest('tr')!
    expect(within(row).getByText('Breakdown')).toBeInTheDocument()
    await userEvent.click(within(row).getByRole('button', { name: 'Approve' }))
    await waitFor(() => expect(rentApi.approveSuspension).toHaveBeenCalledWith(5))
  })

  it('replaces the vehicle with a reason', async () => {
    vi.mocked(rentApi.replaceVehicle).mockResolvedValue({ data: { data: {} } } as never)
    render()
    await userEvent.click(await screen.findByRole('button', { name: 'Replace vehicle' }))
    await userEvent.selectOptions(await screen.findByLabelText('New vehicle'), '8')
    await userEvent.type(screen.getByLabelText('Reason'), 'Engine failure')
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Replace vehicle' }))
    await waitFor(() => expect(rentApi.replaceVehicle).toHaveBeenCalledWith(4, expect.objectContaining({ vehicle_id: 8, reason: 'Engine failure' })))
  })

  it('shows no write buttons to a rent.view-only role', async () => {
    signInVehicle(['fleet.view', 'rent.view'])
    render()
    await screen.findByRole('link', { name: 'Asha Juma' })
    for (const name of ['Change rent', 'Correct', 'Record payment', 'Void', 'Edit deposit and notes', 'Approve', 'Reject', 'Send SMS', 'Pause rent', 'Replace vehicle']) {
      expect(screen.queryByRole('button', { name })).toBeNull()
    }
  })

  it('previews the contract PDF and shows the contract section', async () => {
    vi.mocked(rentApi.contractPdf).mockResolvedValue({ data: new Blob(['%PDF']) } as never)
    const tab = { location: { href: '' }, close: vi.fn() }
    vi.spyOn(window, 'open').mockReturnValue(tab as never)
    URL.createObjectURL = vi.fn(() => 'blob:contract')
    render()

    await userEvent.click(await screen.findByRole('button', { name: 'Preview PDF' }))
    await waitFor(() => expect(rentApi.contractPdf).toHaveBeenCalledWith(4))
    await waitFor(() => expect(tab.location.href).toBe('blob:contract'))
    expect(screen.getByRole('heading', { name: 'Contract' })).toBeInTheDocument()
    expect(screen.getAllByText('Contract not issued').length).toBeGreaterThan(0)
    expect(screen.getByRole('heading', { name: 'Other agreement documents' })).toBeInTheDocument()
  })

  it('cancels an agreement entered by mistake, with a reason', async () => {
    vi.mocked(rentApi.cancelAgreement).mockResolvedValue({ data: { data: detail({ status: 'cancelled' }) } } as never)
    render()
    await userEvent.click(await screen.findByRole('button', { name: 'Cancel agreement' }))
    expect(screen.getByText(/entered by mistake/)).toBeInTheDocument()
    await userEvent.type(screen.getByLabelText('Why is it being cancelled?'), 'Entered twice')
    const buttons = screen.getAllByRole('button', { name: 'Cancel agreement' })
    await userEvent.click(buttons[buttons.length - 1])
    await waitFor(() => expect(rentApi.cancelAgreement).toHaveBeenCalledWith(4, 'Entered twice'))
  })

  it('shows a cancelled agreement as cancelled, without actions', async () => {
    vi.mocked(rentApi.getAgreement).mockResolvedValue({ data: { data: detail({
      status: 'cancelled', ends_on: null, cancellation: { cancelled_at: '2026-12-18T09:00:00+03:00', reason: 'Entered twice', by: 'Eli' },
    }) } } as never)
    render()
    expect(await screen.findByText(/Reason: Entered twice/)).toBeInTheDocument()
    expect(screen.getAllByText('Cancelled').length).toBeGreaterThan(0)
    expect(screen.queryByRole('button', { name: 'Record payment' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Cancel agreement' })).toBeNull()
    expect(screen.queryByRole('button', { name: 'Correct' })).toBeNull()
  })
})
