import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useState } from 'react'
import { rentApi, type RentAgreementDetail } from '@/api/rent'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import RentTermsFields, { EMPTY_RENT_TERMS, rentToOwnPlan, toRentTermsInput, validateRentTerms, type RentTermsValue } from './RentTermsFields'
import { ContractCard, TransferDialog } from './RentToOwn'

vi.mock('@/api/rent', async (orig) => ({
  ...(await orig<typeof import('@/api/rent')>()),
  rentApi: { transferOwnership: vi.fn() },
}))

const rto = (over: Partial<RentTermsValue> = {}): RentTermsValue => ({
  ...EMPTY_RENT_TERMS, frequency: 'daily', amount: '10000', kind: 'rent_to_own', contract_total: '2400000', purchase_deposit: '200000', ...over,
})

function Harness() {
  const [v, setV] = useState<RentTermsValue>({ ...EMPTY_RENT_TERMS, amount: '10000', frequency: 'daily' })
  return <RentTermsFields idPrefix="t" value={v} onChange={setV} showKind />
}

const detail = (over: Partial<RentAgreementDetail> = {}) => ({
  id: 7, status: 'active', kind: 'rent_to_own', starts_on: '2026-10-01', paid: 2400000,
  driver: { id: 9, full_name: 'Asha', phone: null }, vehicle: { id: 5, plate_number: 'MC123' },
  contract: { total: 2400000, purchase_deposit: 0, cash_value: 1200000, remaining: 0, overpaid: 0, paid_off: true, expected_payoff_on: null },
  transfer: null,
  ...over,
}) as unknown as RentAgreementDetail

beforeEach(() => { localStorage.clear(); vi.clearAllMocks(); signInVehicle() })

describe('Rent-to-own terms', () => {
  it('describes the instalments and sends the contract amounts', () => {
    expect(rentToOwnPlan(rto())).toBe('Instalments: 2,400,000 − 200,000 = 2,200,000 at 10,000 / day ≈ 220 days (without pauses).')
    expect(toRentTermsInput(rto())).toMatchObject({ kind: 'rent_to_own', contract_total: 2400000, purchase_deposit: 200000, cash_value: null })
    expect(toRentTermsInput({ ...EMPTY_RENT_TERMS, amount: '5' })).not.toHaveProperty('kind')
  })

  it('checks the contract total and the purchase deposit', () => {
    expect(validateRentTerms(rto({ contract_total: '' })).contract_total).toBe('Enter the contract total.')
    expect(validateRentTerms(rto({ purchase_deposit: '2400000' })).purchase_deposit).toBe('The purchase deposit must be less than the contract total.')
    expect(validateRentTerms(rto())).toEqual({})
  })

  it('shows the contract fields only for rent-to-own', async () => {
    render(<Harness />)
    expect(screen.queryByLabelText('Contract total (TZS)')).toBeNull()
    await userEvent.selectOptions(screen.getByLabelText('Agreement type'), 'rent_to_own')
    expect(screen.getByLabelText('Contract total (TZS)')).toBeInTheDocument()
    expect(screen.getByLabelText('Instalments are paid')).toBeInTheDocument()
    await userEvent.type(screen.getByLabelText('Contract total (TZS)'), '30000')
    expect(screen.getByText('Instalments: 30,000 at 10,000 / day ≈ 3 days (without pauses).')).toBeInTheDocument()
  })
})

describe('ContractCard and TransferDialog', () => {
  it('shows progress and offers the transfer once fully paid', async () => {
    const onTransfer = vi.fn()
    renderFleet(<ContractCard a={detail()} canTransfer onTransfer={onTransfer} />, '/rent/7', '/rent/:id')
    expect(screen.getByRole('progressbar')).toHaveAttribute('aria-valuenow', '100')
    expect(screen.getByText('Fully paid')).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Transfer ownership' }))
    expect(onTransfer).toHaveBeenCalled()
  })

  it('shows the remaining amount and the expected payoff while paying', () => {
    renderFleet(<ContractCard a={detail({ paid: 600000, contract: { total: 2400000, purchase_deposit: 0, cash_value: null, remaining: 1800000, overpaid: 0, paid_off: false, expected_payoff_on: '2027-05-01' } })} canTransfer onTransfer={() => {}} />, '/rent/7', '/rent/:id')
    expect(screen.getByText('Paid 25% of 2,400,000')).toBeInTheDocument()
    expect(screen.getByText('1,800,000')).toBeInTheDocument()
    expect(screen.getByText('2027-05-01')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Transfer ownership' })).toBeNull()
  })

  it('needs a reference and sends the transfer', async () => {
    vi.mocked(rentApi.transferOwnership).mockResolvedValue({ data: { data: {} } } as never)
    renderFleet(<TransferDialog a={detail()} onClose={() => {}} />, '/rent/7', '/rent/:id')
    await userEvent.click(screen.getByRole('button', { name: 'Transfer ownership' }))
    expect(await screen.findByText('Give the reference of the transfer document or receipt.')).toBeInTheDocument()
    await userEvent.type(screen.getByLabelText('Reference (sale document, receipt)'), 'Sale 7/2026')
    await userEvent.click(screen.getByRole('button', { name: 'Transfer ownership' }))
    await waitFor(() => expect(rentApi.transferOwnership).toHaveBeenCalledWith(7, expect.objectContaining({ reference: 'Sale 7/2026' })))
  })
})
