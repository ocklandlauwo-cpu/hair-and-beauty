import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { businessApi } from '@/api/business'
import { authApi } from '@/api/auth'
import { useAuth } from '@/contexts/AuthContext'
import { apiErrorMessage } from '@/lib/utils'
import type { User } from '@/types'

/** Vehicle V3: turn the driver's payment SMS on or off (Business Settings, vehicle businesses). */
export default function PaymentSmsCard() {
  const qc = useQueryClient()
  const { user } = useAuth()
  // Observe the shared ['me'] query (like SmsCard) so a save shows at once.
  const { data: me } = useQuery<User>({
    queryKey: ['me'], queryFn: () => authApi.me().then(r => r.data.data), staleTime: 5 * 60_000, enabled: false,
  })
  const business = (me && user && me.id === user.id ? me.business : null) ?? user?.business
  const on = business?.rent_payment_sms ?? true

  const save = useMutation({
    mutationFn: (value: boolean) => businessApi.updateSettings({ rent_payment_sms: value }),
    onSuccess: (_res, value) => {
      qc.setQueryData<User>(['me'], cur => (cur?.business ? { ...cur, business: { ...cur.business, rent_payment_sms: value } } : cur))
      void qc.invalidateQueries({ queryKey: ['me'] })
      toast.success(value ? 'Drivers will get an SMS for each approved payment.' : 'Payment SMS turned off.')
    },
    onError: err => toast.error(apiErrorMessage(err, 'Failed to save the setting.')),
  })

  return (
    <section className="space-y-2 rounded-2xl border border-warm-200 bg-white p-6">
      <h2 className="text-sm font-semibold text-gray-900">Payment SMS</h2>
      <label className="flex items-center gap-2 text-sm text-gray-700">
        <input
          type="checkbox"
          checked={on}
          disabled={save.isPending}
          onChange={e => save.mutate(e.target.checked)}
          className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-600"
        />
        Send payment SMS to drivers
      </label>
      <p className="text-xs text-gray-500">
        When a rent payment is approved, the driver gets an SMS in Swahili with the amount, the receipt number and what is still owed.
        Each SMS uses one from your monthly allowance.
      </p>
    </section>
  )
}
