import { describe, it, expect } from 'vitest'
import { formatQty, isValidQty, parseQty, qtyInputProps, measureSuffix, PORTIONS } from './quantity'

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
