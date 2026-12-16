import api from '@/lib/axios'
import type { Measure } from '@/lib/quantity'

/** One product's sales in the range and its share of all units / all revenue (percent, 2 dp). */
export interface ProductSaleRateRow {
  product_id: number
  product_name: string
  measure: Measure | null
  category_name: string | null
  units_sold: string
  units_pct: number
  revenue: string
  revenue_pct: number
  sales_count: number
}

export interface ProductSaleRateMeta {
  total_units: string
  total_revenue: string
  sales_count: number
  product_count: number
}

export const reportsApi = {
  productSaleRate: (params: { from: string; to: string; location_id?: number }) =>
    api.get<{ data: ProductSaleRateRow[]; meta: ProductSaleRateMeta }>('/reports/product-sale-rate', { params }),
  downloadWeekly: () =>
    api.get('/reports/weekly', { responseType: 'blob' }),
  downloadMonthly: () =>
    api.get('/reports/monthly', { responseType: 'blob' }),
}

export function triggerBlobDownload(blob: Blob, filename: string): void {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
  URL.revokeObjectURL(url)
}
