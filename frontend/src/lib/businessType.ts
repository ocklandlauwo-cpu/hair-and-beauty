import type { BusinessType } from '@/types'

/** Types that run on the retail engine (products, stock, purchases, sales, shops). */
export const RETAIL_FAMILY: readonly BusinessType[] = ['retail', 'stationery']

export function isRetailFamily(type: BusinessType | null | undefined): boolean {
  return RETAIL_FAMILY.includes(type ?? 'retail')
}
