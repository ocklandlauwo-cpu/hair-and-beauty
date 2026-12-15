import { describe, it, expect } from 'vitest'
import { useState } from 'react'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import RentTermsFields, { EMPTY_RENT_TERMS, toRentTermsInput, validateRentTerms, type RentTermsValue } from './RentTermsFields'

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
})
