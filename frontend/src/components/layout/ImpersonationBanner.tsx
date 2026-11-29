import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Eye } from 'lucide-react'
import { useAuth } from '@/contexts/AuthContext'

/** Fixed amber strip shown while a Super Admin is viewing a business as one of its admins. */
export default function ImpersonationBanner() {
  const { user, isImpersonating, endImpersonation } = useAuth()
  const navigate = useNavigate()
  const [exiting, setExiting] = useState(false)

  if (!user?.impersonation || !isImpersonating) return null

  const exit = async () => {
    setExiting(true)
    const path = await endImpersonation()
    navigate(path, { replace: true })
  }

  return (
    <div
      role="status"
      className="fixed inset-x-0 top-0 z-[60] flex h-10 items-center justify-center gap-2 bg-amber-400 px-4 text-sm font-medium text-amber-950 shadow"
    >
      <Eye size={16} className="shrink-0" aria-hidden="true" />
      <span className="truncate">
        Viewing {user.business?.name ?? 'business'} as {user.name} —{' '}
        <button
          type="button"
          onClick={exit}
          disabled={exiting}
          className="font-semibold underline underline-offset-2 hover:text-amber-800 disabled:opacity-60"
        >
          Exit
        </button>
      </span>
    </div>
  )
}
