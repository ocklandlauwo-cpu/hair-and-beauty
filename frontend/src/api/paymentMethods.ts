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
export const MOBILE_CHANNEL_LABEL = 'Mobile money (all networks)'
export const SALOON_CHANNEL = 'saloon'
