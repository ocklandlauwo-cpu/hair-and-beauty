import api from '@/lib/axios'
import type { Measure, Qty } from '@/lib/quantity'
import type { PaginatedResponse, ApiResponse } from '@/types'

export interface PurchaseItem {
  id: number
  product_id: number
  product_name: string
  measure?: Measure
  quantity: Qty
  unit_cost: string
  /** Money, "20000.00" from the server. */
  line_total: number | string
}

export interface Purchase {
  id: number
  purchased_by: number
  supplier_id?: number | null
  supplier_name: string | null
  invoice_number: string | null
  purchase_date: string
  total_amount: number | string
  deleted_at?: string | null
  delete_reason?: string | null
}

export interface PurchaseDetail extends Purchase {
  items: PurchaseItem[]
}

export interface CreatePurchasePayload {
  /** The store or a shop; required for a seller (their own shop). */
  location_id?: number
  purchase_date: string
  /** A supplier from Settings → Suppliers (its name is kept on the purchase), or a typed name only. */
  supplier_id?: number
  supplier_name?: string
  invoice_number?: string
  notes?: string
  items: Array<{
    product_id: number
    quantity: Qty
    unit_cost: number
    /** Stationery: 'pack' means quantity is in packs and unit_cost is per pack. */
    unit?: 'base' | 'pack'
    expiry_date?: string
    batch_number?: string
  }>
}

export interface ForecastRow {
  product_id: number
  product_name: string
  category_name: string | null
  latest_cost: string
  avg_daily_sales: string
  measure?: Measure
  current_stock: Qty
  projected_need: Qty
  suggested_purchase_qty: Qty
  /** Stationery only (P3-2): what is used up per day, and buying in packs. */
  daily_services?: string
  daily_wastage?: string
  avg_daily_use?: string
  days_left?: number | null
  pack_name?: string | null
  pack_size?: number | null
  packs_to_buy?: number | null
}

/** A shop's share of a stock take-back. The store is always used first, automatically. */
export interface Allocation {
  location_id: number
  quantity: Qty
}

export interface Availability {
  store: { location_id: number; name: string; stock: Qty }
  shops: Array<{ location_id: number; name: string; stock: Qty }>
  removable: Qty
  required: Qty
  needs_allocation: boolean
}

export interface UpdatePurchaseItemPayload {
  quantity?: Qty
  unit_cost?: number
  reason: string
  allocations?: Allocation[]
}

export interface AddPurchaseItemPayload {
  product_id: number
  quantity: Qty
  unit_cost: number
  batch_number?: string
  expiry_date?: string
  reason: string
}

export interface DeletePurchaseItemPayload {
  reason: string
  allocations?: Allocation[]
}

/** Allocations are keyed by product_id. */
export interface DeletePurchasePayload {
  reason: string
  allocations?: Record<number, Allocation[]>
}

export type AdjustmentAction = 'edit_line' | 'add_line' | 'delete_line' | 'delete_purchase'

export interface LineSnapshot {
  id?: number
  product_id?: number
  batch_id?: number | null
  quantity?: Qty
  unit_cost?: string
}

/** A removal plan as recorded: the store's share and each shop's. */
export interface RemovalPlan {
  store: Allocation
  shops: Allocation[]
}

export interface PurchaseAdjustment {
  id: number
  purchase_item_id: number | null
  /** The line's product, for line actions (also resolved for since-deleted lines). */
  product_id: number | null
  action: AdjustmentAction
  old: (LineSnapshot & { items?: LineSnapshot[] }) | null
  new: LineSnapshot | null
  /** A RemovalPlan for a line; for delete_purchase, plans keyed by product_id. */
  allocations: RemovalPlan | Record<string, RemovalPlan> | null
  reason: string
  performed_by: number
  performed_by_name: string | null
  created_at: string
}

/**
 * A recorded purchase. When an admin or store keeper receives into a shop (with the
 * distribution module) it lands in the store and is sent on as a pending distribution.
 */
export interface CreatedPurchase extends Purchase {
  location_id: number
  shop_location_id?: number | null
  pending_distribution?: boolean
  distribution_id?: number | null
}

export const purchasesApi = {
  list: (page = 1, includeDeleted = false) =>
    api.get<PaginatedResponse<Purchase>>('/purchases', {
      params: includeDeleted ? { page, include_deleted: 1 } : { page },
    }),
  show: (id: number) =>
    api.get<ApiResponse<PurchaseDetail>>(`/purchases/${id}`),
  create: (data: CreatePurchasePayload) =>
    api.post<ApiResponse<CreatedPurchase>>('/purchases', data),
  forecast: (locationId: number, months: number) =>
    api.get<{ data: ForecastRow[] }>('/purchases/forecast', { params: { location_id: locationId, months } }),

  // Corrections (admin only, within 30 days of the purchase date)
  availability: (purchaseId: number, itemId: number, remove: number) =>
    api.get<ApiResponse<Availability>>(`/purchases/${purchaseId}/items/${itemId}/availability`, { params: { remove } }),
  updateItem: (purchaseId: number, itemId: number, data: UpdatePurchaseItemPayload) =>
    api.patch<ApiResponse<PurchaseItem>>(`/purchases/${purchaseId}/items/${itemId}`, data),
  addItem: (purchaseId: number, data: AddPurchaseItemPayload) =>
    api.post<ApiResponse<PurchaseItem>>(`/purchases/${purchaseId}/items`, data),
  deleteItem: (purchaseId: number, itemId: number, data: DeletePurchaseItemPayload) =>
    api.delete<{ message: string }>(`/purchases/${purchaseId}/items/${itemId}`, { data }),
  deletePurchase: (purchaseId: number, data: DeletePurchasePayload) =>
    api.delete<{ message: string }>(`/purchases/${purchaseId}`, { data }),
  adjustments: (purchaseId: number) =>
    api.get<{ data: PurchaseAdjustment[]; products: Record<string, string>; measures?: Record<string, Measure> }>(`/purchases/${purchaseId}/adjustments`),
}
