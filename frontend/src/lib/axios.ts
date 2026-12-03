import axios, { type InternalAxiosRequestConfig } from 'axios'
import { toast } from 'sonner'
import type { ApiError } from '@/types'
import { platformBusinessPath, restorePlatformSession } from '@/lib/impersonation'
import { loginPath } from '@/lib/brandedLogin'
import { wasErrorShown } from '@/lib/shownErrors'

declare module 'axios' {
  interface AxiosRequestConfig {
    /** Leave a 401 to the caller (no session restore or redirect). */
    skipAuthRedirect?: boolean
  }
}

const api = axios.create({
  baseURL: import.meta.env.VITE_API_URL ?? 'http://localhost:8000/api/v1',
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
  withCredentials: false,
})

api.interceptors.request.use((config) => {
  const token = localStorage.getItem('auth_token')
  // A request that names its own token keeps it.
  if (token && !config.headers.Authorization) {
    config.headers.Authorization = `Bearer ${token}`
  }
  return config
})

/**
 * True when the failed request was sent with the token that is signed in now. A late or
 * concurrent 401/403 from an earlier identity (e.g. the impersonation token after Exit or
 * after another request already restored the Super Admin) must not touch the current session.
 */
function sentWithCurrentToken(config: InternalAxiosRequestConfig | undefined): boolean {
  const current = localStorage.getItem('auth_token')
  if (!current || !config?.headers) return false
  const sent = config.headers.Authorization ?? config.headers.get?.('Authorization')
  return sent === `Bearer ${current}`
}

api.interceptors.response.use(
  (response) => response,
  async (error: unknown) => {
    if (axios.isAxiosError<ApiError>(error)) {
      if (error.response?.status === 401 && !error.config?.skipAuthRedirect && sentWithCurrentToken(error.config)) {
        // An expired or revoked "log in as" token returns to the Super Admin, not to the login page.
        const restored = restorePlatformSession()
        if (restored) {
          window.location.href = platformBusinessPath(restored.businessId)
        } else {
          localStorage.removeItem('auth_token')
          localStorage.removeItem('auth_user')
          window.location.href = loginPath()
        }
      }
      if (error.response?.status === 403) {
        const body = error.response.data as { code?: string; message?: string } | undefined
        if (body?.code === 'business_inactive' && sentWithCurrentToken(error.config)) {
          const impersonationToken = localStorage.getItem('auth_token')
          const restored = restorePlatformSession()
          if (restored) {
            // End the impersonation on the server too (allowed on an inactive business), before leaving the page.
            try {
              await api.post('/auth/impersonation/end', null, {
                headers: { Authorization: `Bearer ${impersonationToken}` },
                skipAuthRedirect: true,
              })
            } catch { /* already ended or expired */ }
            window.location.href = platformBusinessPath(restored.businessId)
          } else {
            localStorage.removeItem('auth_token')
            localStorage.removeItem('auth_user')
            // The general page: a branded page cannot load an inactive business (the public lookup 404s).
            window.location.href = '/biashara-kidigit?reason=inactive'
          }
        } else if (body?.code === 'subscription_read_only') {
          toast.error(body.message ?? 'Your subscription has expired.')
        } else if (body?.code === 'plan_feature_locked' || body?.code === 'module_disabled') {
          // plan_limit_reached (422) is left to the form that submitted it.
          toast.error(body.message ?? 'This is not available on your plan.')
        } else if (body?.code === 'permission_denied') {
          // The role lacks this permission. Toasted one tick later, so a caller that shows the
          // server message itself (apiErrorMessage marks the error) is not shown it twice; the
          // fixed id collapses repeats (e.g. a query retry) into one toast.
          const message = body.message ?? 'You do not have permission to do this.'
          setTimeout(() => {
            if (!wasErrorShown(error)) toast.error(message, { id: 'permission_denied' })
          }, 0)
        }
      }
      if (error.response?.status === 409) {
        const msg = (error.response.data as { message?: string })?.message
          ?? 'Duplicate submission — this record was already saved.'
        return Promise.reject(new Error(msg))
      }
    }
    return Promise.reject(error)
  },
)

export default api
