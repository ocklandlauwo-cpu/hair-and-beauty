import axios from 'axios'
import { useQueryClient } from '@tanstack/react-query'
import type { Allocation, Availability } from '@/api/purchases'
import { parseQty } from '@/lib/quantity'

/** Corrections are allowed while purchase_date >= today (EAT) − 30 days. The server enforces it too. */
export const CORRECTION_WINDOW_DAYS = 30
export const REASON_MAX = 500

/** Today's date (YYYY-MM-DD) in Africa/Dar_es_Salaam. */
export function todayEat(now: Date = new Date()): string {
  return new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Africa/Dar_es_Salaam', year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(now)
}

export function isWithinCorrectionWindow(purchaseDate: string, now: Date = new Date()): boolean {
  const [y, m, d] = todayEat(now).split('-').map(Number)
  const earliest = new Date(Date.UTC(y, m - 1, d - CORRECTION_WINDOW_DAYS)).toISOString().slice(0, 10)
  return purchaseDate.slice(0, 10) >= earliest
}

export function fmtNumber(n: number | string): string {
  return Number(n).toLocaleString('en-US')
}

/** Validates a reason; returns an error message or null. */
export function reasonError(reason: string): string | null {
  const trimmed = reason.trim()
  if (!trimmed) return 'Reason is required'
  if (trimmed.length > REASON_MAX) return `Reason may not be longer than ${REASON_MAX} characters`
  return null
}

/** Shop take-back amounts keyed by location_id. */
export type TakeBackValue = Record<number, number>

export interface TakeBackStatus {
  fromStore: number
  remainder: number
  allocated: number
  insufficient: boolean
  valid: boolean
}

export function takeBackStatus(a: Availability, value: TakeBackValue): TakeBackStatus {
  const fromStore = Math.min(parseQty(a.required), parseQty(a.store.stock))
  const remainder = parseQty(a.required) - fromStore
  const allocated = a.shops.reduce((sum, s) => sum + (value[s.location_id] ?? 0), 0)
  const insufficient = parseQty(a.removable) < parseQty(a.required)
  return { fromStore, remainder, allocated, insufficient, valid: !insufficient && allocated === remainder }
}

/** The non-zero shop allocations, as the API expects them. */
export function toAllocations(value: TakeBackValue): Allocation[] {
  return Object.entries(value)
    .filter(([, q]) => q > 0)
    .map(([id, q]) => ({ location_id: Number(id), quantity: q }))
}

export function insufficientMessage(removable: number, required: number): string {
  return `Only ${removable} can be removed — ${required - removable} have already been sold`
}

/** A readable message for a correction error (422 codes from the server, validation, or fallback). */
export function correctionErrorMessage(err: unknown, fallback: string): string {
  if (!axios.isAxiosError(err)) return err instanceof Error && err.message ? err.message : fallback
  const data = err.response?.data as
    | { code?: string; message?: string; removable?: number; required?: number; errors?: Record<string, string[]> }
    | undefined
  if (data?.code === 'insufficient_stock_for_correction' && data.removable !== undefined && data.required !== undefined) {
    return insufficientMessage(data.removable, data.required)
  }
  const first = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined
  return first ?? data?.message ?? fallback
}

/** True for a 422 meaning the stock shown is out of date (refetch availability). */
export function isStaleStockError(err: unknown): boolean {
  if (!axios.isAxiosError(err)) return false
  const code = (err.response?.data as { code?: string } | undefined)?.code
  return code === 'allocation_mismatch' || code === 'insufficient_stock_for_correction'
}

export const dangerButton =
  'rounded-xl bg-red-600 px-4 h-10 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50'

const INVALIDATE_KEYS = new Set(['products', 'dashboard', 'charts-purchases', 'suggested-movements'])

/**
 * After a correction: purchases, stock, products and derived views are stale. Availability checks
 * are dropped rather than refetched (a deleted line's would 404).
 */
export function useInvalidateAfterCorrection() {
  const qc = useQueryClient()
  return () => {
    qc.removeQueries({ queryKey: ['purchase-availability'] })
    return qc.invalidateQueries({
      predicate: (q) => {
        const key = q.queryKey[0]
        if (typeof key !== 'string' || key === 'purchase-availability') return false
        return key.startsWith('purchase') || key.startsWith('stock') || INVALIDATE_KEYS.has(key)
      },
    })
  }
}
