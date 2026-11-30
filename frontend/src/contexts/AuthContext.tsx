import { createContext, useCallback, useContext, useState } from 'react'
import type { ReactNode } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import type { User } from '@/types'
import { authApi } from '@/api/auth'
import {
  PLATFORM_TOKEN_KEY,
  clearPlatformSession,
  isImpersonating as hasStashedPlatformSession,
  platformBusinessPath,
  restorePlatformSession,
  stashPlatformSession,
} from '@/lib/impersonation'

interface AuthContextValue {
  user: User | null
  isAuthenticated: boolean
  isImpersonating: boolean
  login: (token: string, user: User) => void
  logout: () => void
  /** Keeps the Super Admin session aside and switches to the impersonation token. The caller navigates to `/`. */
  startImpersonation: (token: string, user: User, expiresAt: string) => void
  /** Ends the impersonation (server errors ignored), restores the Super Admin and resolves to the business detail path. */
  endImpersonation: () => Promise<string>
}

const AuthContext = createContext<AuthContextValue | null>(null)

function readStoredUser(): User | null {
  try {
    const stored = localStorage.getItem('auth_user')
    return stored ? (JSON.parse(stored) as User) : null
  } catch {
    return null
  }
}

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<User | null>(readStoredUser)
  const [impersonating, setImpersonating] = useState<boolean>(hasStashedPlatformSession)

  const queryClient = useQueryClient()

  // Cached queries belong to the signed-in user; drop them on every identity change
  // so the next user on a shared browser never sees the previous user's data.
  const login = useCallback((token: string, newUser: User) => {
    queryClient.clear()
    localStorage.setItem('auth_token', token)
    localStorage.setItem('auth_user', JSON.stringify(newUser))
    setUser(newUser)
  }, [queryClient])

  const logout = useCallback(() => {
    const stashedToken = localStorage.getItem(PLATFORM_TOKEN_KEY)
    const currentToken = localStorage.getItem('auth_token')
    queryClient.clear()
    localStorage.removeItem('auth_token')
    localStorage.removeItem('auth_user')
    clearPlatformSession()
    setImpersonating(false)
    setUser(null)
    // Signing out while viewing a business: Sanctum tokens never expire, so revoke the stashed
    // Super Admin token too instead of only forgetting it. Errors are ignored.
    if (stashedToken) {
      void (async () => {
        if (currentToken) {
          try { await authApi.endImpersonationAs(currentToken) } catch { /* already ended or expired */ }
        }
        try { await authApi.logoutAs(stashedToken) } catch { /* already revoked */ }
      })()
    }
  }, [queryClient])

  const startImpersonation = useCallback((token: string, target: User, expiresAt: string) => {
    const impersonated: User = { ...target, impersonation: { expires_at: expiresAt } }
    queryClient.clear()
    stashPlatformSession(token, impersonated)
    setImpersonating(true)
    setUser(impersonated)
  }, [queryClient])

  const endImpersonation = useCallback(async () => {
    const token = localStorage.getItem('auth_token')
    if (token) {
      try {
        // Explicit token, no 401 redirect: an expired token must not race the caller's navigation.
        await authApi.endImpersonationAs(token)
      } catch {
        // Already expired or revoked; the Super Admin session is restored regardless.
      }
    }
    const restored = restorePlatformSession()
    if (!restored) {
      // Nothing to go back to: don't leave a half-signed-in state.
      logout()
      return '/biashara-kidigit'
    }
    queryClient.clear()
    setImpersonating(false)
    setUser(restored.user)
    return platformBusinessPath(restored.businessId)
  }, [queryClient, logout])

  return (
    <AuthContext.Provider
      value={{
        user,
        isAuthenticated: !!user,
        isImpersonating: impersonating,
        login,
        logout,
        startImpersonation,
        endImpersonation,
      }}
    >
      {children}
    </AuthContext.Provider>
  )
}

export function useAuth(): AuthContextValue {
  const ctx = useContext(AuthContext)
  if (!ctx) throw new Error('useAuth must be used within AuthProvider')
  return ctx
}
