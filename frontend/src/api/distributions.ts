import api from '@/lib/axios'
import type { Measure, Qty } from '@/lib/quantity'
import type { PaginatedResponse, ApiResponse } from '@/types'

export interface Distribution {
  id: number
  from_location_id: number
  to_location_id: number
  to_location_name: string | null
  distributed_by: number
  confirmed_by: number | null
  status: 'pending' | 'confirmed' | 'discrepancy' | 'cancelled'
  distributed_at: string
  confirmed_at: string | null
  notes: string | null
}

export interface DistributionItem {
  id: number
  product_id: number
  product_name: string
  measure?: Measure
  quantity_sent: Qty
  quantity_received: Qty | null
}

export interface DistributionDetail extends Distribution {
  items: DistributionItem[]
}

export interface CreateDistributionPayload {
  from_location_id?: number
  to_location_id: number
  distributed_at: string
  notes?: string
  items: Array<{ product_id: number; quantity_sent: Qty }>
}

export interface ConfirmDistributionPayload {
  items: Array<{ distribution_item_id: number; quantity_received: Qty }>
}

export interface SuggestedMovement {
  product_id: number
  product_name: string
  category_name: string | null
  measure?: Measure
  from_location_id: number
  from_location_name: string
  from_days_of_cover: number | null
  to_location_id: number
  to_location_name: string
  to_days_of_cover: number
  suggested_qty: Qty
}

export interface PendingDistribution {
  id: number
  to_location_name: string | null
  distributed_at: string
  items_count: number
}

export const distributionsApi = {
  pending: () =>
    api.get<{ count: number; data: PendingDistribution[] }>('/distributions/pending'),
  list: (page = 1, status?: Distribution['status']) =>
    api.get<PaginatedResponse<Distribution>>('/distributions', { params: { page, status } }),
  show: (id: number) =>
    api.get<ApiResponse<DistributionDetail>>(`/distributions/${id}`),
  create: (data: CreateDistributionPayload) =>
    api.post<ApiResponse<Distribution>>('/distributions', data),
  confirm: (id: number, data: ConfirmDistributionPayload) =>
    api.post<ApiResponse<Distribution>>(`/distributions/${id}/confirm`, data),
  revert: (id: number) =>
    api.post<ApiResponse<Distribution>>(`/distributions/${id}/revert`),
  cancel: (id: number) =>
    api.post<ApiResponse<Distribution>>(`/distributions/${id}/cancel`),
  suggestedMovements: () =>
    api.get<{ data: SuggestedMovement[] }>('/distributions/suggested-movements'),
}
