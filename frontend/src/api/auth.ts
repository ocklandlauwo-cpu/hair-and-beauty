import api from '@/lib/axios'
import type { ApiResponse, User } from '@/types'

export interface LoginPayload {
  login: string
  password: string
  /** Sent from a branded login page: only that business's staff may sign in. */
  business_slug?: string
}

/** GET /public/businesses/{slug}: the name and logo a branded login page shows. */
export interface PublicBusiness {
  name: string
  logo_url: string | null
}

export interface AuthTokenResponse {
  token: string
  user: User
}

/** Two-step login is on for this user: no token yet, answer the challenge with a code. */
export interface TwoFactorRequired {
  two_factor_required: true
  challenge: string
}

export type LoginResponse = AuthTokenResponse | TwoFactorRequired

export interface TwoFactorStatus {
  allowed: boolean
  enabled: boolean
  recovery_codes_left: number
}

/** Sends a request as a specific token (not the stored one), without the 401 redirect. */
const as = (token: string) => ({ headers: { Authorization: `Bearer ${token}` }, skipAuthRedirect: true })

export const authApi = {
  login: (payload: LoginPayload) =>
    api.post<ApiResponse<LoginResponse>>('/auth/login', payload),

  twoFactorChallenge: (payload: { challenge: string; code?: string; recovery_code?: string }) =>
    api.post<ApiResponse<AuthTokenResponse>>('/auth/two-factor/challenge', payload),

  twoFactorStatus: () => api.get<ApiResponse<TwoFactorStatus>>('/auth/two-factor'),
  twoFactorSetup: (password: string) =>
    api.post<ApiResponse<{ secret: string; otpauth_uri: string }>>('/auth/two-factor/setup', { password }),
  twoFactorConfirm: (code: string) =>
    api.post<ApiResponse<{ recovery_codes: string[] }>>('/auth/two-factor/confirm', { code }),
  twoFactorRecoveryCodes: (password: string) =>
    api.post<ApiResponse<{ recovery_codes: string[] }>>('/auth/two-factor/recovery-codes', { password }),
  twoFactorDisable: (password: string) =>
    api.delete<ApiResponse<{ enabled: false }>>('/auth/two-factor', { data: { password } }),

  publicBusiness: (slug: string) =>
    api.get<ApiResponse<PublicBusiness>>(`/public/businesses/${encodeURIComponent(slug)}`, { skipAuthRedirect: true }),

  me: () => api.get<ApiResponse<User>>('/auth/me'),

  // Clean-up calls made after local storage is cleared, so the tokens are passed explicitly.
  endImpersonationAs: (token: string) => api.post<{ message: string }>('/auth/impersonation/end', null, as(token)),
  logoutAs: (token: string) => api.post<void>('/auth/logout', null, as(token)),
}
