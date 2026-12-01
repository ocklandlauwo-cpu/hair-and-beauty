import { describe, it, expect } from 'vitest'
import { accessFor, lockedText } from './useEntitlements'
import { makeEntitlements, starterEntitlements } from '@/test/entitlements'

describe('accessFor', () => {
  it('allows everything when there is no entitlements payload', () => {
    const a = accessFor(undefined)
    expect(a.hasFeature('ai_reports')).toBe(true)
    expect(a.hasModule('customers')).toBe(true)
    expect(a.lockFor('ai_reports')).toBeNull()
    expect(a.isFull('users')).toBe(false)
    expect(a.directPurchaseRoles).toEqual(['admin', 'store_keeper'])
  })

  it('reads features, modules, locks and limits', () => {
    const a = accessFor(starterEntitlements())
    expect(a.hasFeature('ai_reports')).toBe(false)
    expect(a.hasModule('customers')).toBe(false)
    expect(a.lockFor('ai_reports')).toBe('Available on Professional plan — contact Biashara Kidigit')
    expect(a.isFull('users')).toBe(true)
    expect(a.isFull('products')).toBe(false)
  })

  it('never treats an unlimited limit as full', () => {
    expect(accessFor(makeEntitlements()).isFull('products')).toBe(false)
  })

  it('words a lock with no plan as a higher plan', () => {
    expect(lockedText(null)).toBe('Available on a higher plan — contact Biashara Kidigit')
  })
})
