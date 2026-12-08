import { describe, it, expect } from 'vitest'
import { formatQty, isValidQty, parseQty, qtyInputProps, measureSuffix, PORTIONS, toMilli, fromMilli, qtyError, lineTotal } from './quantity'

describe('formatQty', () => {
  it('trims trailing zeros and groups thousands', () => {
    expect(formatQty('3.000')).toBe('3')
    expect(formatQty('1250.000')).toBe('1,250')
  })
  it('adds the measure suffix', () => {
    expect(formatQty('0.250', 'kg')).toBe('0.25 kg')
    expect(formatQty('1.500', 'litre')).toBe('1.5 L')
    expect(formatQty(2, 'metre')).toBe('2 m')
    expect(formatQty(2, 'piece')).toBe('2')
  })
  it('treats null and junk as 0', () => {
    expect(formatQty(null)).toBe('0')
    expect(parseQty('abc')).toBe(0)
    expect(parseQty(undefined)).toBe(0)
  })
})

describe('isValidQty', () => {
  it('mirrors the server rule', () => {
    expect(isValidQty('1.5', 'piece')).toBe(false)
    expect(isValidQty('2', 'piece')).toBe(true)
    expect(isValidQty('0.125', 'kg')).toBe(true)
    expect(isValidQty('0.1234', 'kg')).toBe(false)
    expect(isValidQty('0', 'kg')).toBe(false)
    expect(isValidQty('0', 'kg', true)).toBe(true)
  })
})

describe('helpers', () => {
  it('has portions, suffixes and input props', () => {
    expect(PORTIONS.map(p => p.value)).toEqual([0.125, 0.25, 0.5, 1])
    expect(measureSuffix('litre')).toBe('L')
    expect(qtyInputProps('piece')).toEqual({ step: '1', min: '1', inputMode: 'numeric' })
    expect(qtyInputProps('kg')).toEqual({ step: '0.001', min: '0.001', inputMode: 'decimal' })
  })
})

describe('toMilli / fromMilli / qtyError', () => {
  it('compares and adds quantities exactly', () => {
    expect(toMilli('0.100') + toMilli(0.2)).toBe(toMilli('0.3'))
    expect(fromMilli(toMilli('10.000') - toMilli('7.5'))).toBe(2.5)
    expect(toMilli(null)).toBe(0)
  })

  it('names the rule for the measure', () => {
    expect(qtyError('3', 'piece')).toBeNull()
    expect(qtyError('1.5', 'piece')).toBe('Quantity must be a whole number of at least 1')
    expect(qtyError('7.5', 'kg')).toBeNull()
    expect(qtyError('0.1234', 'kg')).toBe('Quantity must be more than 0, with at most 3 decimals')
    expect(qtyError('0', 'kg', true)).toBeNull()
    expect(qtyError('-1', 'piece', true)).toBe('Quantity must be a whole number of 0 or more')
  })
})

describe('lineTotal', () => {
  it.each([
    [5, 0.435, 2.18],
    [4.35, 0.5, 2.18],
    [16.74, 0.25, 4.19],
    [3000, 0.125, 375],
    [333.33, 0.333, 111],
    ['1500.00', '2.000', 3000],
    [1000, 0, 0],
  ])('%s x %s = %s', (price, qty, expected) => {
    expect(lineTotal(price, qty)).toBe(expected)
  })
})
