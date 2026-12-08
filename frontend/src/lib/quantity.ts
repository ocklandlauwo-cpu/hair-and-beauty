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
