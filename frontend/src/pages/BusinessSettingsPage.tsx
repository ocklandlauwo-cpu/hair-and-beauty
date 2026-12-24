import { useEffect, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { businessApi } from '@/api/business'
import { useEntitlements } from '@/hooks/useEntitlements'
import { apiErrorMessage } from '@/lib/utils'
import type { BusinessEntitlements, DirectPurchaseRole, User } from '@/types'
import BrandingCard from './settings/BrandingCard'
import PaymentMethodsCard from './settings/PaymentMethodsCard'
import SmsCard from './settings/SmsCard'
import PaymentSmsCard from './settings/PaymentSmsCard'
import OrderSmsCard from './settings/OrderSmsCard'
import ContractTermsCard from './settings/ContractTermsCard'

const ROLES: { value: DirectPurchaseRole; label: string }[] = [
  { value: 'admin', label: 'Admin' },
  { value: 'store_keeper', label: 'Store Keeper' },
  { value: 'seller', label: 'Seller (own shop only)' },
]

/** Admin settings for the business (businesses.settings). */
export default function BusinessSettingsPage() {
  const qc = useQueryClient()
  const { directPurchaseRoles, businessType } = useEntitlements()
  const withAdmin = (list: DirectPurchaseRole[]) => Array.from(new Set<DirectPurchaseRole>(['admin', ...list]))
  const [roles, setRoles] = useState<DirectPurchaseRole[]>(() => withAdmin(directPurchaseRoles))
  // Unsaved edits win; otherwise follow the server (e.g. ['me'] refreshing after load or a save).
  const [dirty, setDirty] = useState(false)
  const serverKey = directPurchaseRoles.join(',')
  useEffect(() => {
    if (!dirty) setRoles(withAdmin(serverKey === '' ? [] : serverKey.split(',') as DirectPurchaseRole[]))
  }, [serverKey, dirty])

  const save = useMutation({
    // Kept in the fixed order admin, store_keeper, seller.
    mutationFn: () => businessApi.updateSettings({
      direct_purchase_roles: ROLES.map(r => r.value).filter(r => roles.includes(r)),
    }),
    onSuccess: (res) => {
      const entitlements: BusinessEntitlements = res.data.data.entitlements
      qc.setQueryData<User>(['me'], (me) =>
        me?.business ? { ...me, business: { ...me.business, entitlements } } : me)
      void qc.invalidateQueries({ queryKey: ['me'] })
      setDirty(false)
      toast.success('Settings saved.')
    },
    onError: (err) => toast.error(apiErrorMessage(err, 'Failed to save settings.')),
  })

  const toggle = (role: DirectPurchaseRole) => {
    setDirty(true)
    setRoles(prev => prev.includes(role) ? prev.filter(r => r !== role) : [...prev, role])
  }

  // A vehicle business has its identity and the payment SMS switch: payment methods, summaries, wholesale and purchasing are retail.
  if (businessType === 'vehicle') {
    return (
      <div className="mx-auto max-w-2xl space-y-6">
        <h1 className="text-xl font-semibold text-gray-900">Business Settings</h1>
        <BrandingCard />
        <PaymentSmsCard />
        <ContractTermsCard />
      </div>
    )
  }

  return (
    <div className="mx-auto max-w-2xl space-y-6">
      <h1 className="text-xl font-semibold text-gray-900">Business Settings</h1>

      <BrandingCard />
      <PaymentMethodsCard />
      <SmsCard />
      {businessType === 'stationery' && <OrderSmsCard />}

      <form
        onSubmit={(e) => { e.preventDefault(); save.mutate() }}
        className="space-y-4 rounded-2xl border border-warm-200 bg-white p-6"
      >
        <fieldset className="space-y-3">
          <legend className="text-sm font-semibold text-gray-900">Who can receive purchases directly into a shop</legend>
          <p className="text-xs text-gray-500">
            Purchases into the central store stay with admins and store keepers.
          </p>
          {ROLES.map(r => (
            <label key={r.value} className="flex items-center gap-2 text-sm text-gray-700">
              <input
                type="checkbox"
                checked={r.value === 'admin' || roles.includes(r.value)}
                disabled={r.value === 'admin'}
                onChange={() => toggle(r.value)}
                className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-600"
              />
              {r.label}
            </label>
          ))}
        </fieldset>

        <button
          type="submit"
          disabled={save.isPending}
          className="rounded-md bg-primary-600 px-6 h-10 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50"
        >
          {save.isPending ? 'Saving…' : 'Save'}
        </button>
      </form>
    </div>
  )
}
