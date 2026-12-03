import api from '@/lib/axios'
import type { ApiResponse } from '@/types'

export type PaymentMethodType = 'mobile_money' | 'bank' | 'cash'

/** A business's own payment method (GET /payment-methods). `code` is what sales and deposits store. */
export interface BusinessPaymentMethod {
  id: number
  code: string
  name: string
  type: PaymentMethodType
  is_active: boolean
  sort_order: number
}

export const PAYMENT_TYPE_LABEL: Record<PaymentMethodType, string> = {
  mobile_money: 'Mobile money',
  bank: 'Bank',
  cash: 'Cash',
}

export const PAYMENT_TYPES: PaymentMethodType[] = ['mobile_money', 'bank', 'cash']

export const paymentMethodsApi = {
  /** Active methods for any business user; `all` (settings.manage) also returns switched-off ones. */
  list: (all = false) =>
    api.get<ApiResponse<BusinessPaymentMethod[]>>('/payment-methods', { params: all ? { all: 1 } : undefined }),
  create: (data: { name: string; type: PaymentMethodType; is_active?: boolean }) =>
    api.post<ApiResponse<BusinessPaymentMethod>>('/payment-methods', data),
  update: (id: number, data: Partial<{ name: string; type: PaymentMethodType; is_active: boolean; sort_order: number }>) =>
    api.put<ApiResponse<BusinessPaymentMethod>>(`/payment-methods/${id}`, data),
}

/** Methods grouped by type, in the order Mobile money, Bank, Cash; empty groups dropped. */
export function groupByType<T extends { type: PaymentMethodType | null }>(methods: T[]): { type: PaymentMethodType; label: string; items: T[] }[] {
  return PAYMENT_TYPES
    .map((type) => ({ type, label: PAYMENT_TYPE_LABEL[type], items: methods.filter((m) => m.type === type) }))
    .filter((g) => g.items.length > 0)
}

/** The bank deposit channel for every mobile money method together. */
export const MOBILE_CHANNEL = 'mobile'
export const SALOON_CHANNEL = 'saloon'

/**
 * The five methods the pre-Project-4 backend accepts. The sale form falls back to them when
 * GET /payment-methods fails (e.g. the frontend is live before the new backend), so sellers
 * can keep selling. NMB first: it is the default, as before.
 */
export const LEGACY_PAYMENT_METHODS: BusinessPaymentMethod[] = [
  { id: -1, code: 'nmb', name: 'NMB', type: 'bank', is_active: true, sort_order: 1 },
  { id: -2, code: 'airtel', name: 'Airtel', type: 'mobile_money', is_active: true, sort_order: 2 },
  { id: -3, code: 'vodacom', name: 'Vodacom', type: 'mobile_money', is_active: true, sort_order: 3 },
  { id: -4, code: 'tigo', name: 'Tigo', type: 'mobile_money', is_active: true, sort_order: 4 },
  { id: -5, code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 5 },
]
