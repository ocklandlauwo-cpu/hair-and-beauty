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
}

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
