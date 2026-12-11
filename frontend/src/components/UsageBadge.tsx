import { limitFullText, useEntitlements } from '@/hooks/useEntitlements'
import { cn } from '@/lib/utils'
import type { LimitName } from '@/types'

const LABELS: Record<LimitName, string> = { shops: 'Shops', users: 'Users', products: 'Products', vehicles: 'Vehicles' }

/** "Users: 7 of 10" / "Products: 1,240 (unlimited)", with the limit message when full. Nothing without entitlements. */
export default function UsageBadge({ limit }: { limit: LimitName }) {
  const access = useEntitlements()
  const usage = access.limit(limit)
  if (!usage) return null
  const full = access.isFull(limit)
  const used = usage.used.toLocaleString('en-US')
  const text = usage.max === null
    ? `${LABELS[limit]}: ${used} (unlimited)`
    : `${LABELS[limit]}: ${used} of ${usage.max.toLocaleString('en-US')}`

  return (
    <div className="flex flex-wrap items-center gap-2">
      <span
        data-testid={`usage-${limit}`}
        className={cn(
          'rounded-full px-2.5 py-0.5 text-xs font-semibold',
          full ? 'bg-amber-50 text-amber-800' : 'bg-warm-100 text-gray-700',
        )}
      >
        {text}
      </span>
      {full && usage.max !== null && (
        <span className="text-xs text-amber-800">{limitFullText(limit, usage.max)}</span>
      )}
    </div>
  )
}
