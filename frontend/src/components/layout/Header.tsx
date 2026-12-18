import { LogOut, Menu, ShieldCheck } from 'lucide-react'
import { Link, useNavigate } from 'react-router-dom'
import { useAuth } from '@/contexts/AuthContext'
import PendingDistributionsBell from './PendingDistributionsBell'
import LowStockBell from './LowStockBell'
import { useEntitlements } from '@/hooks/useEntitlements'
import { isRetailFamily } from '@/lib/businessType'
import { loginPath } from '@/lib/brandedLogin'
import { useBusinessBrand } from '@/hooks/useBusinessBrand'

interface HeaderProps {
  onMenuClick: () => void
}

export default function Header({ onMenuClick }: HeaderProps) {
  const { user, logout } = useAuth()
  const { hasModule, businessType } = useEntitlements()
  const hasDistribution = hasModule('distribution')
  // The bells read retail endpoints (stock alerts, distributions): a vehicle business gets none.
  const retail = isRetailFamily(businessType)
  const navigate = useNavigate()
  const brand = useBusinessBrand()

  const handleLogout = () => {
    // Read before logout: a branded sign-in returns to that business's page.
    const to = loginPath()
    logout()
    navigate(to, { replace: true })
  }

  return (
    <header className="flex h-16 shrink-0 items-center border-b border-warm-100 bg-white px-4 sm:px-6">
      <button
        onClick={onMenuClick}
        className="lg:hidden mr-3 rounded-lg p-1.5 text-gray-500 hover:bg-warm-50 hover:text-gray-800 transition-colors"
        aria-label="Open navigation"
      >
        <Menu size={20} />
      </button>

      <div className="flex flex-1 items-center justify-end gap-3 min-w-0">
        {user && retail && <LowStockBell />}
        {user && retail && hasDistribution && <PendingDistributionsBell />}
        {user && (
          <div className="flex items-center gap-2 min-w-0">
            {brand && (
              <span className="hidden md:flex items-center gap-2 min-w-0">
                {brand.logoUrl && (
                  <img src={brand.logoUrl} alt="" className="h-7 w-7 shrink-0 rounded-md object-contain" />
                )}
                <span className="text-sm font-semibold text-primary-900 truncate">{brand.displayName}</span>
              </span>
            )}
            <span className="hidden sm:block text-sm font-medium text-gray-700 truncate">{user.name}</span>
            {/* The business's own role name (e.g. "Senior Seller"); else the base role. */}
            {user.custom_role?.name ? (
              <span className="rounded-full bg-primary-50 px-2.5 py-0.5 text-xs font-semibold text-primary-700 whitespace-nowrap">
                {user.custom_role.name}
              </span>
            ) : (
              <span className="rounded-full bg-primary-50 px-2.5 py-0.5 text-xs font-semibold text-primary-700 capitalize whitespace-nowrap">
                {user.role.replace('_', ' ')}
              </span>
            )}
          </div>
        )}
        {user?.role === 'admin' && (
          <Link
            to="/account/security"
            className="flex items-center gap-1.5 rounded-lg border border-warm-200 px-2.5 h-8 text-sm text-gray-500 hover:bg-warm-50 hover:text-gray-800 transition-colors whitespace-nowrap"
            aria-label="Two-step login"
            title="Two-step login"
          >
            <ShieldCheck size={14} />
          </Link>
        )}
        <button
          onClick={handleLogout}
          className="flex items-center gap-1.5 rounded-lg border border-warm-200 px-3 h-8 text-sm text-gray-500 hover:bg-warm-50 hover:text-gray-800 transition-colors whitespace-nowrap"
          aria-label="Sign out"
        >
          <LogOut size={14} />
          <span className="hidden sm:inline">Sign out</span>
        </button>
      </div>
    </header>
  )
}
