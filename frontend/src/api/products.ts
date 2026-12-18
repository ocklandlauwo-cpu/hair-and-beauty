import api from '@/lib/axios'
import type { PaginatedResponse, ApiResponse } from '@/types'
import type { Measure, Qty } from '@/lib/quantity'

export interface Product {
  id: number
  category_id: number
  category_name?: string
  name: string
  sku: string | null
  unit: string
  measure: Measure
  wholesale_threshold: number | string
  wholesale_price: string
  retail_price: string
  latest_cost: string
  is_active: boolean
  /** Only on show: the form uses these to lock the measure. */
  has_stock_history?: boolean
  has_fractional_history?: boolean
  /** Stationery only: the pack a product is also bought and sold in (e.g. a ream of 500 sheets). */
  pack_name?: string | null
  pack_size?: number | null
  pack_price?: string | null
  brand?: string | null
  specification?: string | null
  size?: string | null
  usage?: ProductUsage | null
  /** Stationery only: weighted average cost per base unit. */
  avg_cost?: string | null
}

export type ProductUsage = 'sale' | 'service' | 'both'

export interface ProductPayload {
  category_id: number
  name: string
  sku?: string
  unit?: string
  measure?: Measure
  wholesale_threshold?: Qty
  /** Price fields need products.set_prices; an edit without that permission leaves them out. */
  wholesale_price?: number
  retail_price?: number
  is_active?: boolean
  /** Stationery only (refused for other business types). */
  pack_name?: string | null
  pack_size?: number | null
  pack_price?: number | null
  brand?: string | null
  specification?: string | null
  size?: string | null
  usage?: ProductUsage | null
}

export const productsApi = {
  list: (params?: { page?: number; search?: string; per_page?: number }) =>
    api.get<PaginatedResponse<Product>>('/products', { params }),
  show: (id: number) =>
    api.get<ApiResponse<Product>>(`/products/${id}`),
  create: (data: ProductPayload) =>
    api.post<ApiResponse<Product>>('/products', data),
  update: (id: number, data: Partial<ProductPayload>) =>
    api.put<ApiResponse<Product>>(`/products/${id}`, data),
  delete: (id: number) =>
    api.delete(`/products/${id}`),
}
