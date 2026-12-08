export type Measure = 'piece' | 'kg' | 'litre' | 'metre'
/** The API returns quantities as numeric strings ("3.000"); inputs and older code use numbers. */
export type Qty = number | string

export function parseQty(v: Qty | null | undefined): number {
  if (v === null || v === undefined || v === '') return 0
  const n = typeof v === 'number' ? v : parseFloat(v)
  return Number.isFinite(n) ? n : 0
}

export function measureSuffix(m?: Measure): string {
  switch (m) {
    case 'kg': return 'kg'
    case 'litre': return 'L'
    case 'metre': return 'm'
    default: return ''
  }
}

/** "3.000" -> "3", "1250.000" -> "1,250", "0.250" kg -> "0.25 kg". */
export function formatQty(v: Qty | null | undefined, measure?: Measure): string {
  const text = parseQty(v).toLocaleString('en-US', { maximumFractionDigits: 3 })
  const suffix = measureSuffix(measure)
  return suffix ? `${text} ${suffix}` : text
}

/** Mirrors the server rule: pieces are whole numbers, measured products take up to 3 decimals. */
export function isValidQty(v: string, measure: Measure, allowZero = false): boolean {
  const s = v.trim()
  const pattern = measure === 'piece' ? /^\d+$/ : /^\d+(\.\d{1,3})?$/
  if (!pattern.test(s)) return false
  return allowZero || parseFloat(s) > 0
}

export const PORTIONS = [
  { label: '⅛', value: 0.125 },
  { label: '¼', value: 0.25 },
  { label: '½', value: 0.5 },
  { label: '1', value: 1 },
]

export function qtyInputProps(measure: Measure): { step: string; min: string; inputMode: 'numeric' | 'decimal' } {
  return measure === 'piece'
    ? { step: '1', min: '1', inputMode: 'numeric' }
    : { step: '0.001', min: '0.001', inputMode: 'decimal' }
}

/** A quantity in exact integer thousandths: compare, add and subtract without float drift. */
export function toMilli(v: Qty | null | undefined): number {
  return Math.round(parseQty(v) * 1000)
}

/** Back from thousandths to a quantity (at most 3 decimals). */
export function fromMilli(m: number): number {
  return m / 1000
}

/** The input error for a quantity, or null when valid (whole numbers for pieces, up to 3 decimals otherwise). */
export function qtyError(v: string, measure: Measure = 'piece', allowZero = false): string | null {
  if (isValidQty(v, measure, allowZero)) return null
  if (measure === 'piece') return allowZero ? 'Quantity must be a whole number of 0 or more' : 'Quantity must be a whole number of at least 1'
  return allowZero ? 'Quantity must be 0 or more, with at most 3 decimals' : 'Quantity must be more than 0, with at most 3 decimals'
}

/**
 * A line total in money, half-up to 2 decimals as the server computes it. Done in integers (cents x thousandths)
 * so exact ties round up; BigInt because price (1e10 cents) x qty (1e12) exceeds 2^53.
 */
export function lineTotal(price: Qty, qty: Qty): number {
  const p = parseQty(price)
  const q = parseQty(qty)
  if (!(p > 0) || !(q > 0)) return 0
  const c = BigInt(Math.round(p * 100)) * BigInt(Math.round(q * 1000))
  return Number((c + 500n) / 1000n) / 100
}
