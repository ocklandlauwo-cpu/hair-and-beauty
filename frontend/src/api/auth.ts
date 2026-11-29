import api from '@/lib/axios'
import type { ApiResponse, User } from '@/types'

export interface LoginPayload {
  login: string
  password: string
}

export interface AuthTokenResponse {
  token: string
  user: User
}

/** Sends a request as a specific token (not the stored one), without the 401 redirect. */
const as = (token: string) => ({ headers: { Authorization: `Bearer ${token}` }, skipAuthRedirect: true })

export const authApi = {
  login: (payload: LoginPayload) =>
    api.post<ApiResponse<AuthTokenResponse>>('/auth/login', payload),

  logout: () => api.post<void>('/auth/logout'),

  me: () => api.get<ApiResponse<User>>('/auth/me'),

  endImpersonation: () => api.post<{ message: string }>('/auth/impersonation/end'),

  // Clean-up calls made after local storage is cleared, so the tokens are passed explicitly.
  endImpersonationAs: (token: string) => api.post<{ message: string }>('/auth/impersonation/end', null, as(token)),
  logoutAs: (token: string) => api.post<void>('/auth/logout', null, as(token)),
}
