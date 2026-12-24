import api from '@/lib/axios'

/** Stationery customer orders and debt (Phase 2, P2-4). */

export type OrderStatus = 'quotation' | 'confirmed' | 'in_progress' | 'completed' | 'delivered' | 'cancelled'

export const ORDER_STATUS_LABELS: Record<OrderStatus, string> = {
  quotation: 'Quotation', confirmed: 'Confirmed', in_progress: 'In progress',
  completed: 'Completed', delivered: 'Delivered', cancelled: 'Cancelled',
}

export interface OrderLine {
  id: number
  kind: 'product' | 'service'
  product_id: number | null
  service_id: number | null
  name: string
  unit: 'base' | 'pack'
  unit_label: string | null
  quantity: string
  duplex: boolean
  unit_price: string
  line_total: string
}

export interface OrderPayment {
  id: number
  kind: 'payment' | 'refund'
  amount: string
  payment_method: string
  paid_on: string
  received_by_name: string | null
  voided: boolean
  void_reason: string | null
}

export interface CustomerOrder {
  id: number
  status: OrderStatus
  client_id: number
  client_name: string | null
  client_phone: string | null
  location_id: number
  location_name: string | null
  due_date: string | null
  overdue: boolean
  assigned_user_id: number | null
  assigned_name: string | null
  notes: string | null
  total: string
  paid: string
  balance: string
  sale_id: number | null
  created_at: string | null
  cancel_reason: string | null
  /** P3-1: the "ready for collection" SMS was sent, or why not. */
  ready_sms_at?: string | null
  ready_sms_error?: string | null
  lines: OrderLine[]
  /** Only on the detail: the order's SMS (ready and debt reminders). */
  sms?: Array<{ kind: 'order_ready' | 'debt_reminder'; status: 'pending' | 'sent' | 'failed' | 'skipped'; automatic: boolean; sent_at: string | null; error: string | null }>
  /** Only on the detail. */
  payments?: OrderPayment[]
}

export interface OrderPayload {
  client_id: number
  location_id?: number
  due_date?: string | null
  assigned_user_id?: number | null
  notes?: string | null
  items: Array<{ product_id: number; quantity: number; unit?: 'base' | 'pack' }>
  services: Array<{ service_id: number; quantity: number; duplex?: boolean }>
}

export interface OrdersReport {
  period: { from: string; to: string }
  by_status: Array<{ status: OrderStatus; orders: number; total: string }>
  payments: Array<{ payment_method: string; name: string; amount: string }>
  payments_total: string
  debt: Array<{ client_id: number; order_ids: number[]; client_name: string | null; phone: string | null; orders: number; balance: string; overdue: string }>
  debt_total: string
}

type One = Promise<{ data: { data: CustomerOrder } }>

export const ordersApi = {
  list: (status?: OrderStatus | 'open' | 'debt') => api.get<{ data: CustomerOrder[] }>('/orders', { params: status ? { status } : undefined }),
  show: (id: number) => api.get<{ data: CustomerOrder }>(`/orders/${id}`),
  create: (data: OrderPayload): One => api.post(`/orders`, data),
  update: (id: number, data: Partial<OrderPayload>): One => api.put(`/orders/${id}`, data),
  step: (id: number, step: 'confirm' | 'start' | 'complete' | 'deliver', data?: { assigned_user_id?: number | null }): One => api.post(`/orders/${id}/${step}`, data ?? {}),
  cancel: (id: number, data: { reason: string; refund_amount?: number; refund_method?: string }): One => api.post(`/orders/${id}/cancel`, data),
  pay: (id: number, data: { amount: number; payment_method: string; paid_on?: string }): One => api.post(`/orders/${id}/payments`, data),
  remind: (id: number): One => api.post(`/orders/${id}/remind`),
  voidPayment: (id: number, paymentId: number, reason: string): One => api.post(`/orders/${id}/payments/${paymentId}/void`, { reason }),
  report: (params: { from: string; to: string }) => api.get<{ data: OrdersReport }>('/reports/orders', { params }),
}
