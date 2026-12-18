import api from '@/lib/axios'
import type { Measure, Qty } from '@/lib/quantity'

export interface StockRow {
  id: number  // synthetic: product_id (used as DataTable key)
  product_id: number
  product_name: string
  sku: string | null
  location_id: number
  location_name: string
  location_type: string
  measure?: Measure
  current_stock: Qty
}

export interface ExpiryAlert {
  id: number  // batch_id (used as DataTable key)
  batch_id: number
  product_id: number
  product_name: string
  batch_number: string | null
  expiry_date: string
  days_until_expiry: number
}

export interface LowStockAlert {
  id: number  // product_id (used as DataTable key)
  product_id: number
  product_name: string
  location_id: number
  location_name: string
  location_type: 'store' | 'shop'
  measure?: Measure
  current_stock: Qty
  avg_daily_sales: string
  days_of_cover: number | null
}

export interface SlowStockAlert {
  product_id: number
  product_name: string
  category_name: string | null
  retail_price: string
  measure?: Measure
  total_stock: Qty
  days_since_last_sale: number | null
}

export type MovementType =
  | 'purchase'
  | 'distribution_in'
  | 'distribution_out'
  | 'sale'
  | 'sale_revert'
  | 'adjustment'
  | 'purchase_correction'
  | 'distribution_revert'
  | 'distribution_cancel'
  | 'service_use'
  | 'service_use_revert'
  | 'wastage'
  | 'wastage_revert'

export interface StockMovement {
  id: number
  movement_type: MovementType
  quantity: Qty
  created_at: string
}

export interface StockMovementHistoryMeta {
  current_page: number
  last_page: number
  per_page: number
  total: number
  product_name: string | null
  measure?: Measure
  location_name: string | null
}

export interface StockMovementHistoryResponse {
  data: StockMovement[]
  meta: StockMovementHistoryMeta
}

export interface AdjustPayload {
  product_id: number
  location_id: number
  new_quantity: Qty
  notes?: string
}

// ── Movement label + colour map (shared by the Stock page's inline preview
// and the full-history page) ────────────────────────────────────────────
export const MOVEMENT_META: Record<MovementType, { label: string; increase: boolean | null }> = {
  purchase:         { label: 'Purchase',         increase: true  },
  distribution_in:  { label: 'Distribution In',  increase: true  },
  sale_revert:      { label: 'Sale Revert',       increase: true  },
  distribution_out: { label: 'Distribution Out',  increase: false },
  sale:             { label: 'Sale',              increase: false },
  adjustment:       { label: 'Adjustment',        increase: null  },
  purchase_correction: { label: 'Purchase Correction', increase: null },
  distribution_revert: { label: 'Distribution Revert', increase: null },
  distribution_cancel: { label: 'Distribution Cancel', increase: null },
  service_use:      { label: 'Used by a service', increase: false },
  service_use_revert: { label: 'Service Revert',  increase: true  },
  wastage:          { label: 'Wastage',           increase: false },
  wastage_revert:   { label: 'Wastage Reversed',  increase: true  },
}

// Safe lookup: an unknown type (a newer backend) shows its raw name, coloured by sign.
export function movementMeta(t: string): { label: string; increase: boolean | null } {
  return (MOVEMENT_META as Record<string, { label: string; increase: boolean | null }>)[t] ?? { label: t, increase: null }
}

export const stockApi = {
  current: () => api.get<{ data: StockRow[] }>('/stock'),
  movements: (productId: number, locationId: number) =>
    api.get<{ data: StockMovement[] }>('/stock/movements', {
      params: { product_id: productId, location_id: locationId },
    }),
  movementsHistory: (productId: number, locationId: number, page = 1) =>
    api.get<StockMovementHistoryResponse>('/stock/movements/history', {
      params: { product_id: productId, location_id: locationId, page },
    }),
  expiryAlerts: () => api.get<{ data: ExpiryAlert[] }>('/stock/alerts/expiry'),
  lowStockAlerts: () => api.get<{ data: LowStockAlert[] }>('/stock/alerts/low'),
  slowStockAlerts: () => api.get<{ data: SlowStockAlert[] }>('/stock/alerts/slow'),
  adjust: (payload: AdjustPayload) => api.post<{ message: string; new_quantity: Qty }>('/stock/adjust', payload),
}
