import { LogOut, ShieldCheck } from 'lucide-react'
import { Link, NavLink, Outlet, useNavigate } from 'react-router-dom'
import { useAuth } from '@/contexts/AuthContext'

const NAV = [
  { to: '/platform/businesses', label: 'Businesses' },
  { to: '/platform/plans', label: 'Plans' },
  { to: '/platform/revenue', label: 'Revenue' },
]

export default function PlatformLayout() {
  const { user, logout } = useAuth()
  const navigate = useNavigate()

  const handleLogout = () => {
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
          <Link
            to="/platform/account/security"
            className="flex items-center rounded-lg border border-white/30 px-2.5 h-8 text-sm text-white hover:bg-white/10 transition-colors"
            aria-label="Two-step login"
            title="Two-step login"
          >
            <ShieldCheck size={14} />
          </Link>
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
      <nav aria-label="Platform" className="flex gap-1 overflow-x-auto border-b border-warm-200 bg-white px-4 sm:px-6">
        {NAV.map((n) => (
          <NavLink
            key={n.to}
            to={n.to}
            className={({ isActive }) =>
              `whitespace-nowrap border-b-2 px-3 py-3 text-sm font-medium ${isActive ? 'border-primary-600 text-primary-700' : 'border-transparent text-gray-600 hover:text-gray-900'}`
            }
          >
            {n.label}
          </NavLink>
        ))}
      </nav>
      <main className="p-4 sm:p-6">
        <Outlet />
      </main>
    </div>
  )
}
