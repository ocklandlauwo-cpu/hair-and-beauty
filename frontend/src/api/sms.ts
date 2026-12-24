import api from '@/lib/axios'
import type { ApiResponse, PaginatedResponse } from '@/types'

export interface SmsTopup {
  entry_id: number
  quantity: number
  used: number
  left: number
  period_end: string
}

/** GET /sms/usage and the Super Admin business detail `sms` (backend SmsBalance::toArray). */
export interface SmsUsage {
  enabled: boolean
  allowance: number
  allowance_used: number
  topups: SmsTopup[]
  left: number
}

export interface SmsMessageRow {
  id: number
  kind: 'summary' | 'customer' | 'rent_payment' | 'order_ready' | 'debt_reminder'
  phone: string
  label: string
  segments: number
  status: 'pending' | 'sent' | 'failed' | 'skipped'
  error: string | null
  created_at: string | null
}

export interface SmsSendResult {
  sent: number
  failed: number
  skipped: number
  segments_charged: number
  message_ids: number[]
}

export const smsApi = {
  usage: () => api.get<ApiResponse<SmsUsage>>('/sms/usage'),
  messages: (page = 1) => api.get<PaginatedResponse<SmsMessageRow>>('/sms/messages', { params: { page } }),
  sendToCustomers: (data: { message: string; client_ids: number[] }) =>
    api.post<ApiResponse<SmsSendResult>>('/sms/customers', data),
}

const GSM_BASIC = new Set(
  "@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà",
)
const GSM_EXTENSION = new Set('^{}\\[~]|€\f')

/** SMS segments a text costs (mirror of backend SmsSegments::count). Empty text is 0. */
export function smsSegments(text: string): number {
  if (text === '') return 0
  let gsm = 0
  let ucs2 = false
  for (const ch of text) {
    if (GSM_BASIC.has(ch)) gsm += 1
    else if (GSM_EXTENSION.has(ch)) gsm += 2
    else { ucs2 = true; break }
  }
  if (!ucs2) return gsm <= 160 ? 1 : Math.ceil(gsm / 153)
  const units = text.length // UTF-16 code units, as the backend counts
  return units <= 70 ? 1 : Math.ceil(units / 67)
}

/** "SMS this month: 28 of 40 used · 100 top-up left" (the top-up part only when the business has top-ups). */
export function smsUsageLine(u: SmsUsage): string {
  const line = `SMS this month: ${u.allowance_used} of ${u.allowance} used`
  if (u.topups.length === 0) return line
  return `${line} · ${u.topups.reduce((n, t) => n + t.left, 0)} top-up left`
}
