import api from '@/lib/axios'
import type { BusinessAccess } from '@/types'

export interface SubscriptionPlan {
  code: string
  name: string
  max_shops: number
  max_users: number
  max_products: number | null
  sms_per_month: number
}

export interface SubscriptionHistoryEntry {
  type: 'subscription' | 'addon' | 'extension'
  plan_name: string | null
  billing_cycle: 'monthly' | 'annual' | null
  addon_type: 'branch' | 'user' | 'sms' | null
  addon_quantity: number | null
  period_start: string | null
  period_end: string | null
  amount: string | number
  paid_at: string | null
  note: string | null
}

export interface BusinessSubscription {
  plan: SubscriptionPlan | null
  access: BusinessAccess
  entries: SubscriptionHistoryEntry[]
}

export const businessApi = {
  // This endpoint returns the payload unwrapped (no `data` envelope).
  subscription: () => api.get<BusinessSubscription>('/business/subscription'),
}
