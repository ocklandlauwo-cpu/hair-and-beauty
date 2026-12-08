import api from '@/lib/axios'
import type { Measure, Qty } from '@/lib/quantity'

export interface TopClient {
  client_id: number
  client_name: string
  phone: string | null
  location_name: string | null
  total_purchases: number
  total_spend: string
  avg_order_value: string
  last_purchase_date: string
}

export interface FastestProduct {
  product_id: number
  product_name: string
  category_name: string | null
  measure?: Measure
  units_sold: Qty
  revenue: string
  velocity: string
  current_stock: Qty
  days_of_stock_left: number | null
}

export type TopClientsPeriod = 'all' | 'month' | 'year' | '30d' | '90d'

export const aiReportsApi = {
  topClients: (period: TopClientsPeriod = 'all') =>
    api.get<{ data: TopClient[] }>('/ai-reports/top-clients', { params: { period } }),
  fastestProducts: (period: TopClientsPeriod = 'all') =>
    api.get<{ data: FastestProduct[] }>('/ai-reports/fastest-products', { params: { period } }),
}
