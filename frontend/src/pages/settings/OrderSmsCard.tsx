import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { businessApi } from '@/api/business'
import { authApi } from '@/api/auth'
import { useAuth } from '@/contexts/AuthContext'
import { apiErrorMessage } from '@/lib/utils'
import type { User } from '@/types'

/** Stationery P3-1: the order-ready SMS and the automatic debt reminders (Business Settings). */
export default function OrderSmsCard() {
  const qc = useQueryClient()
  const { user } = useAuth()
  const { data: me } = useQuery<User>({
    queryKey: ['me'], queryFn: () => authApi.me().then(r => r.data.data), staleTime: 5 * 60_000, enabled: false,
  })
  const business = (me && user && me.id === user.id ? me.business : null) ?? user?.business
  const ready = business?.order_ready_sms ?? true
  const debt = business?.debt_reminder_sms ?? true

  const save = useMutation({
    mutationFn: (change: { order_ready_sms?: boolean; debt_reminder_sms?: boolean }) => businessApi.updateSettings(change),
    onSuccess: (_res, change) => {
      qc.setQueryData<User>(['me'], cur => (cur?.business ? { ...cur, business: { ...cur.business, ...change } } : cur))
      void qc.invalidateQueries({ queryKey: ['me'] })
      toast.success('Saved.')
    },
    onError: err => toast.error(apiErrorMessage(err, 'Failed to save the setting.')),
  })

  return (
    <section className="space-y-2 rounded-2xl border border-warm-200 bg-white p-6" aria-label="Customer order SMS">
      <h2 className="text-sm font-semibold text-gray-900">Customer order SMS</h2>
      <label className="flex items-center gap-2 text-sm text-gray-700">
        <input type="checkbox" checked={ready} disabled={save.isPending} onChange={e => save.mutate({ order_ready_sms: e.target.checked })}
          className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-600" />
        Text the customer when an order is ready
      </label>
      <label className="flex items-center gap-2 text-sm text-gray-700">
        <input type="checkbox" checked={debt} disabled={save.isPending} onChange={e => save.mutate({ debt_reminder_sms: e.target.checked })}
          className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-600" />
        Send automatic debt reminders
      </label>
      <p className="text-xs text-gray-500">
        Reminders go at 9:00 from the collection deadline (or 3 days after completion), then every 7 days while money is owed, at most 3 per order.
        You can also send one from an order or the debt report. Each SMS uses one from your allowance.
      </p>
    </section>
  )
}
