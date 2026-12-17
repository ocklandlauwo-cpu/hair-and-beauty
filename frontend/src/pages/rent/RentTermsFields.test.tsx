import { describe, it, expect } from 'vitest'
import { useState } from 'react'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import RentTermsFields, { EMPTY_RENT_TERMS, rentToOwnPlan, toRentTermsInput, validateRentTerms, type RentTermsValue } from './RentTermsFields'
import { fmtRent } from '@/api/rent'

function Harness() {
  const [v, setV] = useState<RentTermsValue>(EMPTY_RENT_TERMS)
  return <RentTermsFields idPrefix="t" value={v} onChange={setV} />
}

describe('RentTermsFields', () => {
  it('shows the due day only for weekly rent', async () => {
    render(<Harness />)
    expect(screen.getByLabelText('Due day')).toBeInTheDocument()
    await userEvent.selectOptions(screen.getByLabelText('Rent is paid'), 'daily')
    expect(screen.queryByLabelText('Due day')).toBeNull()
  })

  it('requires the due day for weekly rent and drops it for daily', () => {
    const weekly = { ...EMPTY_RENT_TERMS, amount: '70000', due_weekday: '' }
    expect(validateRentTerms(weekly)).toHaveProperty('due_weekday')
    expect(validateRentTerms({ ...weekly, frequency: 'daily' })).toEqual({})
    expect(toRentTermsInput({ ...weekly, frequency: 'daily', due_weekday: '6' })).toEqual({ frequency: 'daily', amount: 70000, grace_days: 0 })
  })

  it('rejects a missing amount and grace days over 30', () => {
    const e = validateRentTerms({ ...EMPTY_RENT_TERMS, amount: '', grace_days: '31' })
    expect(Object.keys(e).sort()).toEqual(['amount', 'grace_days'])
  })

  it('offers monthly rent with a day of the month, and only then', async () => {
    render(<Harness />)
    expect(screen.queryByLabelText('Due day of month')).toBeNull()
    await userEvent.selectOptions(screen.getByLabelText('Rent is paid'), 'monthly')
    expect(screen.queryByLabelText('Due day')).toBeNull()
    expect(screen.getByLabelText('Rent amount per month (TZS)')).toBeInTheDocument()
    const day = screen.getByLabelText('Due day of month')
    expect(screen.getByRole('option', { name: '31 (or the last day)' })).toBeInTheDocument()
    await userEvent.selectOptions(day, '15')
    expect(day).toHaveValue('15')
  })

  it('requires the due day of month for monthly rent and sends it, without a weekday', () => {
    const monthly: RentTermsValue = { ...EMPTY_RENT_TERMS, frequency: 'monthly', amount: '300000', due_day: '' }
    expect(validateRentTerms(monthly)).toHaveProperty('due_day')
    expect(toRentTermsInput({ ...monthly, due_day: '31' })).toEqual({ frequency: 'monthly', amount: 300000, due_day: 31, grace_days: 0 })
    expect(toRentTermsInput({ ...monthly, frequency: 'weekly', due_day: '31' })).not.toHaveProperty('due_day')
  })

  it('formats monthly rent and the rent-to-own plan in months', () => {
    expect(fmtRent({ amount: 300000, frequency: 'monthly', due_weekday: null, due_day: 15 })).toBe('300,000 / month (day 15)')
    const plan = rentToOwnPlan({ ...EMPTY_RENT_TERMS, kind: 'rent_to_own', frequency: 'monthly', amount: '300000', contract_total: '1000000' })
    expect(plan).toBe('Instalments: 1,000,000 at 300,000 / month ≈ 4 months (without pauses).')
  })
})
