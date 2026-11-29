import type { User } from '@/types'

/**
 * "Log in as" session storage. While a Super Admin views a business as one of its admins,
 * their own token and user are kept aside under the platform_* keys and the impersonation
 * token takes the normal auth_* slots. Shared by AuthContext and the axios 401 handler so
 * both restore the Super Admin session the same way.
 */
export const PLATFORM_TOKEN_KEY = 'platform_auth_token'
export const PLATFORM_USER_KEY = 'platform_auth_user'

function readUser(key: string): User | null {
  try {
    const raw = localStorage.getItem(key)
    return raw ? (JSON.parse(raw) as User) : null
  } catch {
    return null
  }
}

export function isImpersonating(): boolean {
  return localStorage.getItem(PLATFORM_TOKEN_KEY) !== null
}

/** Moves the current (Super Admin) session aside and stores the impersonation session. */
export function stashPlatformSession(token: string, user: User): void {
  const currentToken = localStorage.getItem('auth_token')
  const currentUser = localStorage.getItem('auth_user')
  // Never overwrite a stashed Super Admin session with an impersonation one.
  if (!isImpersonating() && currentToken && currentUser) {
    localStorage.setItem(PLATFORM_TOKEN_KEY, currentToken)
    localStorage.setItem(PLATFORM_USER_KEY, currentUser)
  }
  localStorage.setItem('auth_token', token)
  localStorage.setItem('auth_user', JSON.stringify(user))
}

/**
 * Puts the stashed Super Admin session back in the auth_* slots. Returns the restored user and
 * the id of the business that was being viewed, or null when there was nothing to restore.
 */
export function restorePlatformSession(): { user: User; businessId: number | null } | null {
  const token = localStorage.getItem(PLATFORM_TOKEN_KEY)
  const user = readUser(PLATFORM_USER_KEY)
  if (!token || !user) {
    clearPlatformSession()
    return null
  }
  const businessId = readUser('auth_user')?.business?.id ?? null
  localStorage.setItem('auth_token', token)
  localStorage.setItem('auth_user', JSON.stringify(user))
  clearPlatformSession()
  return { user, businessId }
}

export function clearPlatformSession(): void {
  localStorage.removeItem(PLATFORM_TOKEN_KEY)
  localStorage.removeItem(PLATFORM_USER_KEY)
}

export function platformBusinessPath(businessId: number | null): string {
  return businessId ? `/platform/businesses/${businessId}` : '/platform/businesses'
}
