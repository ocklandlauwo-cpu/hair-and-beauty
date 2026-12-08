import { describe, it, expect } from 'vitest'
import { useState } from 'react'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { Availability } from '@/api/purchases'
import type { Measure } from '@/lib/quantity'
import StockTakeBackStep from './StockTakeBackStep'
import { isWithinCorrectionWindow, takeBackStatus, type TakeBackValue } from './corrections'

const availability: Availability = {
  store: { location_id: 1, name: 'Main Store', stock: 3 },
  shops: [
    { location_id: 2, name: 'Kariakoo', stock: 4 },
    { location_id: 3, name: 'Sinza', stock: 2 },
  ],
  removable: 9,
  required: 8,
  needs_allocation: true,
}

function Harness({ a = availability, measure }: { a?: Availability; measure?: Measure }) {
  const [value, setValue] = useState<TakeBackValue>({})
  const status = takeBackStatus(a, value)
  return (
    <>
      <StockTakeBackStep availability={a} value={value} onChange={setValue} measure={measure} />
      <button disabled={!status.valid}>Confirm</button>
    </>
  )
}

describe('StockTakeBackStep', () => {
  it('takes the store share automatically and lists shops with their stock', () => {
    render(<Harness />)
    expect(screen.getByText('Main Store')).toBeInTheDocument()
    expect(screen.getByText(/takes 3/i)).toBeInTheDocument()
    expect(screen.getByLabelText('Take from Kariakoo')).toHaveAttribute('max', '4')
    expect(screen.getByLabelText('Take from Sinza')).toHaveAttribute('max', '2')
    expect(screen.getByRole('status')).toHaveTextContent('0 of 5')
  })

  it('enables Confirm only when the shop total equals the remainder', async () => {
    const user = userEvent.setup()
    render(<Harness />)
    const confirm = screen.getByRole('button', { name: 'Confirm' })
    expect(confirm).toBeDisabled()

    await user.type(screen.getByLabelText('Take from Kariakoo'), '4')
    expect(screen.getByRole('status')).toHaveTextContent('4 of 5')
    expect(confirm).toBeDisabled()

    await user.type(screen.getByLabelText('Take from Sinza'), '1')
    expect(screen.getByRole('status')).toHaveTextContent('5 of 5')
    expect(confirm).toBeEnabled()

    await user.clear(screen.getByLabelText('Take from Sinza'))
    await user.type(screen.getByLabelText('Take from Sinza'), '2')
    expect(screen.getByRole('status')).toHaveTextContent('6 of 5')
    expect(confirm).toBeDisabled()
  })

  it('clamps an input to the shop stock', async () => {
    const user = userEvent.setup()
    render(<Harness />)
    await user.type(screen.getByLabelText('Take from Sinza'), '9')
    expect(screen.getByLabelText('Take from Sinza')).toHaveValue(2)
  })

  it('shows the insufficient-stock message and blocks', () => {
    render(<Harness a={{ ...availability, removable: 6, required: 10 }} />)
    expect(screen.getByRole('alert')).toHaveTextContent('Only 6 can be removed — 4 have already been sold')
    expect(screen.queryByLabelText('Take from Kariakoo')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeDisabled()
  })
})

describe('StockTakeBackStep with a measured product', () => {
  const kg: Availability = {
    store: { location_id: 1, name: 'Main Store', stock: '0.700' },
    shops: [
      { location_id: 2, name: 'Kariakoo', stock: '0.500' },
      { location_id: 3, name: 'Sinza', stock: '2.000' },
    ],
    removable: '3.200',
    required: '1.000',
    needs_allocation: true,
  }

  it('shows kg amounts and accepts decimal shares that add up exactly', async () => {
    const user = userEvent.setup()
    render(<Harness a={kg} measure="kg" />)
    expect(screen.getByText(/takes 0.7 kg/i)).toBeInTheDocument()
    expect(screen.getByText('1 kg to remove.', { exact: false })).toBeInTheDocument()

    await user.type(screen.getByLabelText('Take from Kariakoo'), '0.1')
    await user.type(screen.getByLabelText('Take from Sinza'), '0.2')
    // 0.1 + 0.2 !== 0.3 in floats; the shares must still match the 0.3 kg remainder.
    expect(screen.getByRole('status')).toHaveTextContent('0.3 kg of 0.3 kg')
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeEnabled()
  })

  it('names the shortfall in kg', () => {
    render(<Harness a={{ ...kg, removable: '0.500', required: '2.500' }} measure="kg" />)
    expect(screen.getByRole('alert')).toHaveTextContent('Only 0.5 kg can be removed — 2 kg have already been sold')
  })

  it('keeps pieces whole', async () => {
    const user = userEvent.setup()
    render(<Harness />)
    await user.type(screen.getByLabelText('Take from Kariakoo'), '1.5')
    expect(screen.getByRole('status')).toHaveTextContent('1 of 5')
  })
})

describe('isWithinCorrectionWindow', () => {
  // 2026-11-30 22:30 UTC is already 2026-12-01 in Dar es Salaam (UTC+3).
  const now = new Date('2026-11-30T22:30:00Z')

  it('uses the EAT date for the 30-day cut-off', () => {
    expect(isWithinCorrectionWindow('2026-11-01', now)).toBe(true)
    expect(isWithinCorrectionWindow('2026-10-31T00:00:00.000000Z', now)).toBe(false)
    expect(isWithinCorrectionWindow('2026-10-31', new Date('2026-11-30T12:00:00Z'))).toBe(true)
  })
})
