import { LogOut } from 'lucide-react'
import { Outlet, useNavigate } from 'react-router-dom'
import { useAuth } from '@/contexts/AuthContext'
import { authApi } from '@/api/auth'

export default function PlatformLayout() {
  const { user, logout } = useAuth()
  const navigate = useNavigate()

  const handleLogout = async () => {
    try { await authApi.logout() } catch { /* ignore */ }
    logout()
    navigate('/biashara-kidigit', { replace: true })
  }

  return (
    <div className="min-h-screen bg-gray-50">
      <header className="flex h-16 items-center justify-between bg-primary-900 px-4 sm:px-6">
        <div className="min-w-0">
          <p className="text-base font-extrabold text-white leading-tight">Biashara Kidigit</p>
          <p className="hidden sm:block text-xs text-primary-100">Biashara Yako, Mkononi Mwako</p>
        </div>
        <div className="flex items-center gap-3">
          {user && <span className="hidden sm:block text-sm text-white truncate">{user.name}</span>}
          <button
            onClick={handleLogout}
            className="flex items-center gap-1.5 rounded-lg border border-white/30 px-3 h-8 text-sm text-white hover:bg-white/10 transition-colors whitespace-nowrap"
            aria-label="Sign out"
          >
            <LogOut size={14} />
            <span className="hidden sm:inline">Sign out</span>
          </button>
        </div>
      </header>
      <main className="p-4 sm:p-6">
        <Outlet />
      </main>
    </div>
  )
}
