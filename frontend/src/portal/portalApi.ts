import axios from 'axios'

/**
 * Vehicle V7 driver portal: its own axios instance and its own session (driver_token / driver_session),
 * never the staff session. A 401 ends the portal session and returns to the portal login.
 */

export const TOKEN_KEY = 'driver_token'
export const SESSION_KEY = 'driver_session'

export interface PortalSession {
  token: string
  slug: string
  driver: { id: number; full_name: string }
  business: { name: string; logo_url: string | null; slug: string }
}

export function readSession(): PortalSession | null {
  try {
    const raw = localStorage.getItem(SESSION_KEY)
    return raw ? (JSON.parse(raw) as PortalSession) : null
  } catch {
    return null
  }
}

export function saveSession(s: PortalSession): void {
  localStorage.setItem(TOKEN_KEY, s.token)
  localStorage.setItem(SESSION_KEY, JSON.stringify(s))
}

export function clearSession(): void {
  localStorage.removeItem(TOKEN_KEY)
  localStorage.removeItem(SESSION_KEY)
}

const portal = axios.create({
  baseURL: `${import.meta.env.VITE_API_URL ?? 'http://localhost:8000/api/v1'}/driver-portal`,
  headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
})

portal.interceptors.request.use(config => {
  const token = localStorage.getItem(TOKEN_KEY)
  if (token) config.headers.Authorization = `Bearer ${token}`
  return config
})

portal.interceptors.response.use(
  r => r,
  error => {
    if (axios.isAxiosError(error) && error.response?.status === 401 && !error.config?.url?.endsWith('/login')) {
      const slug = readSession()?.slug
      clearSession()
      if (slug) window.location.href = `/driver/${slug}`
    }
    return Promise.reject(error)
  },
)

export interface Totals { due_to_date: number; paid: number; arrears: number; credit: number; days_overdue: number; oldest_unpaid_due_on: string | null }

export interface PortalAgreement {
  id: number
  status: 'active' | 'ended'
  starts_on: string
  ends_on: string | null
  vehicle: { plate_number: string } | null
  rent: { amount: number; frequency: 'daily' | 'weekly' | 'monthly'; due_weekday: number | null; due_day?: number | null } | null
  totals: Totals
  next_due: { due_on: string; amount: number; paid: number } | null
  pending: { amount: number; count: number }
  kind?: 'rent' | 'rent_to_own'
  /** Rent-to-own progress (null on plain rent). */
  contract?: { total: number; remaining: number; paid_off: boolean; expected_payoff_on: string | null } | null
}

export interface PortalPeriod {
  start: string; end: string; due_on: string; days: number; paused_days: number; due: number; paid: number
  status: 'paid' | 'partial' | 'unpaid' | 'paused' | 'current'
}

export interface PortalPayment {
  id: number; amount: number; paid_on: string; method: string; reference: string | null
  status: 'pending' | 'approved' | 'rejected'; receipt_no: string | null; voided: boolean; vehicle: string | null
}

export interface PortalRequests {
  /** All pauses on the driver's agreements; the note fields only on pauses the driver asked for (from_me). */
  suspensions: { id: number; reason: string; starts_on: string; ends_on: string; days: number; status: string; from_me: boolean; notes?: string | null; decision_note?: string | null; cancel_reason?: string | null }[]
  incidents: { id: number; type: string; occurred_on: string; location: string | null; description: string; status: 'open' | 'resolved'; resolution: string | null; vehicle: string | null; from_me: boolean }[]
}

export const portalApi = {
  login: (body: { business: string; phone: string; pin: string }) =>
    portal.post<{ data: { token: string; driver: PortalSession['driver']; business: PortalSession['business'] } }>('/login', body),
  logout: () => portal.post('/logout'),
  me: () => portal.get<{ data: { driver: { id: number; full_name: string; phone: string }; business: PortalSession['business']; writable: boolean } }>('/me'),
  overview: () => portal.get<{ data: PortalAgreement[] }>('/overview'),
  schedule: (agreementId: number) => portal.get<{ data: PortalPeriod[] }>(`/agreements/${agreementId}/schedule`),
  payments: () => portal.get<{ data: PortalPayment[] }>('/payments'),
  receipt: (id: number) => portal.get<Blob>(`/payments/${id}/receipt`, { responseType: 'blob' }),
  requests: () => portal.get<{ data: PortalRequests }>('/requests'),
  requestPause: (body: { agreement_id: number; reason: string; starts_on: string; ends_on: string; notes?: string | null }) =>
    portal.post<{ data: { id: number; status: string } }>('/suspensions', body),
  reportIncident: (body: { type: string; occurred_on: string; location?: string | null; description: string }) =>
    portal.post<{ data: { id: number; status: string } }>('/incidents', body),
}

/** The first field error or message of a failed request. */
export function portalError(err: unknown, fallback: string): string {
  if (axios.isAxiosError(err)) {
    const data = err.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined
    const first = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined
    return first ?? data?.message ?? fallback
  }
  return fallback
}
