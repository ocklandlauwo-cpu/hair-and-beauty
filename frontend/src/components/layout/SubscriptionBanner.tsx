import { useQuery } from '@tanstack/react-query'
import { AlertTriangle } from 'lucide-react'
import { authApi } from '@/api/auth'
import { useAuth } from '@/contexts/AuthContext'
import { cn } from '@/lib/utils'
import type { BusinessAccess, Role } from '@/types'

const READ_ONLY_MESSAGE =
  'Read-only: your subscription has expired. You can view and export data. Contact Biashara Kidigit to renew.'

export interface BannerContent {
  tone: 'amber' | 'red'
  text: string
}

export function bannerFor(role: Role, access: BusinessAccess | undefined | null): BannerContent | null {
  if (!access) return null

  if (access.status === 'read_only') return { tone: 'red', text: READ_ONLY_MESSAGE }
  if (role !== 'admin') return null

  if (access.status === 'grace') {
    return {
      tone: 'red',
      text: `Your subscription ended on ${access.ends_at}. Access becomes read-only on ${access.grace_ends_at}.`,
    }
  }

  if ((access.status === 'active' || access.status === 'trial')
    && access.days_left !== null && access.days_left >= 0 && access.days_left <= 7) {
    const n = access.days_left
    const when = n === 0 ? 'today' : `in ${n} ${n === 1 ? 'day' : 'days'}`
    const prefix = access.status === 'trial' ? 'Free trial: ' : ''
    return { tone: 'amber', text: `${prefix}Your subscription ends ${when}.` }
  }

  return null
}

export default function SubscriptionBanner() {
  const { user } = useAuth()

  // Re-read the status so it stays fresh after a payment is recorded.
  const { data: me } = useQuery({
    queryKey: ['me'],
    queryFn: () => authApi.me().then((r) => r.data.data),
    staleTime: 5 * 60_000,
    enabled: !!user,
  })

  if (!user) return null
  const access = me?.business?.access ?? user.business?.access
  const banner = bannerFor(user.role, access)
  if (!banner) return null

  return (
    <div
      role="status"
      className={cn(
        'flex items-start gap-2 border-b px-4 py-2 text-sm font-medium sm:px-6',
        banner.tone === 'red'
          ? 'border-red-200 bg-red-50 text-red-800'
          : 'border-amber-200 bg-amber-50 text-amber-800',
      )}
    >
      <AlertTriangle size={16} className="mt-0.5 shrink-0" aria-hidden="true" />
      <span>{banner.text}</span>
    </div>
  )
}
