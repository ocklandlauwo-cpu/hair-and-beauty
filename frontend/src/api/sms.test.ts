import { describe, it, expect } from 'vitest'
import { smsSegments } from './sms'

describe('smsSegments (mirror of the backend rule)', () => {
  it('counts empty text as 0', () => expect(smsSegments('')).toBe(0))
  it('160 GSM characters are 1 SMS, 161 are 2', () => {
    expect(smsSegments('a'.repeat(160))).toBe(1)
    expect(smsSegments('a'.repeat(161))).toBe(2)
  })
  it('306 GSM characters are 2 SMS, 307 are 3', () => {
    expect(smsSegments('a'.repeat(306))).toBe(2)
    expect(smsSegments('a'.repeat(307))).toBe(3)
  })
  it('extension characters count twice', () => {
    expect(smsSegments('{'.repeat(80))).toBe(1)
    expect(smsSegments('{'.repeat(81))).toBe(2)
    expect(smsSegments('a'.repeat(159) + '€')).toBe(2)
    expect(smsSegments('a'.repeat(158) + '€')).toBe(1)
  })
  it('a backslash is a GSM extension character (counts twice, not UCS-2)', () => {
    expect(smsSegments('\\'.repeat(80))).toBe(1)
    expect(smsSegments('\\'.repeat(81))).toBe(2)
    expect(smsSegments('a'.repeat(99) + '\\')).toBe(1)
  })
  it('a non-GSM character switches to UCS-2 (70 / 67)', () => {
    expect(smsSegments('ç' + 'a'.repeat(69))).toBe(1)
    expect(smsSegments('ç' + 'a'.repeat(70))).toBe(2)
    expect(smsSegments('ç' + 'a'.repeat(133))).toBe(2)
    expect(smsSegments('ç' + 'a'.repeat(134))).toBe(3)
  })
  it('an emoji is two UTF-16 units', () => {
    expect(smsSegments('😀'.repeat(35))).toBe(1)
    expect(smsSegments('😀'.repeat(36))).toBe(2)
  })
})
