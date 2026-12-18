import api from '@/lib/axios'
import type { Measure, Qty } from '@/lib/quantity'
import type { PaginatedResponse, ApiResponse } from '@/types'

export interface Sale {
  id: number
  location_id: number
  location_name: string
  sold_by: number
  client_id: number | null
  client_name: string | null
  /** The method code stored on the sale; `payment_method_name` is its current name. */
  payment_method: string
  payment_method_name?: string
  total_amount: string
  discount_amount: string
  is_reverted: boolean
  sale_date: string
}

export interface SaleItem {
  product_id: number
  quantity: Qty
  unit_price?: number
  batch_id?: number
  /** Stationery: 'pack' means quantity is in packs and unit_price (if given) is per pack. */
  unit?: 'base' | 'pack'
}

export interface SaleDetailItem {
  id: number
  product_id: number
  product_name: string
  batch_id: number | null
  measure?: Measure
  quantity: Qty
  unit_price: string
  price_tier: string
}

export interface SaleDetailService {
  id: number
  service_id: number
  service_name: string
  charge_unit: string | null
  quantity: Qty
  duplex: boolean
  unit_price: string
}

export interface SaleDetail extends Sale {
  items: SaleDetailItem[]
  /** Stationery service lines (absent on older responses). */
  services?: SaleDetailService[]
}

export interface SalesAnalysisRow {
  product_id: number
  product_name: string
  measure?: Measure
  quantity_sold: Qty
  shop: string
}

export interface CreateSalePayload {
  /** An active payment method code of the business (GET /payment-methods). */
  payment_method: string
  sale_date: string
  location_id?: number
  client_id?: number
  discount_amount?: number
  items: SaleItem[]
  /** Stationery service lines: whole charged units at the service's fixed price. */
  services?: SaleServiceLine[]
}

export interface SaleServiceLine {
  service_id: number
  quantity: number
  /** Two sides per sheet of per-sheet paper; still charged per side. */
  duplex?: boolean
}

export const salesApi = {
  list: (params?: { page?: number; location_id?: number | ''; date_from?: string; date_to?: string }) =>
    api.get<PaginatedResponse<Sale>>('/sales', { params }),
  show: (id: number) =>
    api.get<{ data: SaleDetail }>(`/sales/${id}`),
  create: (data: CreateSalePayload) =>
    api.post<ApiResponse<Sale>>('/sales', data),
  revert: (id: number, reason: string) =>
    api.post<ApiResponse<Sale>>(`/sales/${id}/revert`, { reason }),
  analysis: (params?: { location_id?: number | ''; date_from?: string; date_to?: string; search?: string; page?: number }) =>
    api.get<PaginatedResponse<SalesAnalysisRow>>('/sales/analysis', { params }),
}
