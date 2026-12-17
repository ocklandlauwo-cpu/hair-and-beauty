import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import axios from 'axios'
import { toast } from 'sonner'
import { Plus } from 'lucide-react'
import { businessApi, type SubscriptionHistoryEntry } from '@/api/business'
import { locationsApi, type Location } from '@/api/locations'
import DataTable from '@/components/ui/DataTable'
import Badge from '@/components/ui/Badge'
import UsageBadge from '@/components/UsageBadge'
import { limitFullText, useEntitlements } from '@/hooks/useEntitlements'
import type { AccessStatus } from '@/types'

const STATUS_LABEL: Record<AccessStatus, string> = {
  inactive: 'Inactive',
  trial: 'Free trial',
  active: 'Active',
  grace: 'Grace period',
  read_only: 'Read-only',
}

function describeEntry(e: SubscriptionHistoryEntry): string {
  if (e.type === 'addon') return `Add-on: ${e.addon_type ?? ''}${e.addon_quantity ? ` x${e.addon_quantity}` : ''}`
  if (e.type === 'extension') return 'Extension'
  return `${e.plan_name ?? 'Subscription'}${e.billing_cycle ? ` (${e.billing_cycle})` : ''}`
}

function formatAmount(v: string | number): string {
  const n = Number(v)
  return Number.isFinite(n) ? n.toLocaleString('en-US') : String(v)
}

function AddShopDialog({ onClose }: { onClose: () => void }) {
  const qc = useQueryClient()
  const [name, setName] = useState('')
  const [error, setError] = useState<string | null>(null)

  const create = useMutation({
    mutationFn: (n: string) => locationsApi.create(n),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['locations'] })
      qc.invalidateQueries({ queryKey: ['me'] }) // usage badge
      toast.success('Shop added.')
      onClose()
    },
    onError: (err) => {
      if (axios.isAxiosError(err) && err.response?.status === 403 &&
        (err.response.data as { code?: string } | undefined)?.code === 'subscription_read_only') {
        // The interceptor already toasted the read-only notice.
        onClose()
        return
      }
      const data = axios.isAxiosError(err) ? (err.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined) : undefined
      setError(data?.errors?.name?.[0] ?? data?.message ?? 'Could not add the shop.')
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const trimmed = name.trim()
    if (!trimmed) { setError('Shop name is required.'); return }
    setError(null)
    create.mutate(trimmed)
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4">
      <form onSubmit={submit} role="dialog" aria-label="Add shop" className="w-full max-w-sm rounded-2xl bg-white p-6 shadow-xl space-y-4">
        <h2 className="text-base font-semibold text-gray-900">Add shop</h2>
        <div className="space-y-1.5">
          <label htmlFor="shop-name" className="block text-sm font-medium text-gray-700">Shop name</label>
          <input
            id="shop-name"
            value={name}
            onChange={(e) => setName(e.target.value)}
            maxLength={100}
            autoFocus
            className="block w-full rounded-lg border border-warm-200 px-3 h-10 text-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20"
          />
          {error && <p role="alert" className="text-xs text-red-600">{error}</p>}
        </div>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className="rounded-xl border border-warm-200 px-4 h-10 text-sm font-medium text-gray-700 hover:bg-warm-100">
            Cancel
          </button>
          <button type="submit" disabled={create.isPending} className="rounded-xl bg-primary-600 px-4 h-10 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50">
            {create.isPending ? 'Saving…' : 'Save'}
          </button>
        </div>
      </form>
    </div>
  )
}

export default function SubscriptionPage() {
  const [adding, setAdding] = useState(false)
  const entitlements = useEntitlements()
  const vehicle = entitlements.businessType === 'vehicle'
  const shopsFull = entitlements.isFull('shops')
  const shopsMax = entitlements.limit('shops')?.max ?? null

  const sub = useQuery({
    queryKey: ['business', 'subscription'],
    queryFn: () => businessApi.subscription().then((r) => r.data),
  })
  const shops = useQuery({
    queryKey: ['locations'],
    queryFn: () => locationsApi.list().then((r) => r.data.data),
    // /locations is a retail endpoint.
    enabled: !vehicle,
  })

  const plan = sub.data?.plan
  const access = sub.data?.access

  return (
    <div className="space-y-6">
      <h1 className="text-xl font-bold text-gray-900">My subscription</h1>

      {sub.isError ? (
        <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
          Could not load your subscription.{' '}
          <button type="button" onClick={() => sub.refetch()} className="font-semibold underline">Try again</button>
        </div>
      ) : (
        <section className="rounded-2xl border border-warm-200 bg-white p-5">
          <dl className="grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
            <div>
              <dt className="text-gray-500">Plan</dt>
              <dd data-testid="plan-name" className="font-semibold text-gray-900">{plan?.name ?? '—'}</dd>
            </div>
            <div>
              <dt className="text-gray-500">Status</dt>
              <dd className="font-semibold text-gray-900">
                {access ? <Badge variant={access.status === 'active' || access.status === 'trial' ? 'success' : 'danger'}>{STATUS_LABEL[access.status]}</Badge> : '—'}
              </dd>
            </div>
            <div>
              <dt className="text-gray-500">Ends on</dt>
              <dd data-testid="ends-at" className="font-semibold text-gray-900">{access?.ends_at ?? '—'}</dd>
            </div>
            <div>
              <dt className="text-gray-500">Read-only from</dt>
              <dd className="font-semibold text-gray-900">{access?.grace_ends_at ?? '—'}</dd>
            </div>
            {plan && (
              <>
                {vehicle ? (
                  <>
                    <div><dt className="text-gray-500">Vehicles</dt><dd className="font-semibold text-gray-900">{plan.max_vehicles ?? 'Unlimited'}</dd></div>
                    <div><dt className="text-gray-500">Users</dt><dd className="font-semibold text-gray-900">{plan.max_users}</dd></div>
                  </>
                ) : (
                  <>
                    <div><dt className="text-gray-500">Shops</dt><dd className="font-semibold text-gray-900">{plan.max_shops}</dd></div>
                    <div><dt className="text-gray-500">Users</dt><dd className="font-semibold text-gray-900">{plan.max_users}</dd></div>
                    <div><dt className="text-gray-500">Products</dt><dd className="font-semibold text-gray-900">{plan.max_products === null ? 'Unlimited' : plan.max_products.toLocaleString('en-US')}</dd></div>
                  </>
                )}
                <div><dt className="text-gray-500">SMS per month</dt><dd className="font-semibold text-gray-900">{plan.sms_per_month}</dd></div>
              </>
            )}
          </dl>
        </section>
      )}

      <section className="space-y-2">
        <h2 className="text-base font-semibold text-gray-900">Payment history</h2>
        <div className="rounded-2xl border border-warm-200 bg-white">
          <DataTable<SubscriptionHistoryEntry & { id: number }>
            isLoading={sub.isLoading}
            data={(sub.data?.entries ?? []).map((e, i) => ({ ...e, id: i }))}
            emptyMessage="No payments recorded yet."
            columns={[
              { key: 'type', header: 'Item', render: (e) => describeEntry(e) },
              { key: 'period_start', header: 'Period', render: (e) => `${e.period_start ?? '—'} to ${e.period_end ?? '—'}` },
              { key: 'amount', header: 'Amount (TZS)', render: (e) => formatAmount(e.amount) },
              { key: 'paid_at', header: 'Paid on', render: (e) => e.paid_at ?? '—' },
              { key: 'note', header: 'Note', render: (e) => e.note ?? '' },
            ]}
          />
        </div>
      </section>

      {entitlements.entitlements?.trial_capped_to && (
        <p role="note" className="rounded-xl bg-blue-50 px-4 py-3 text-sm text-blue-800">
          Until your first payment, limits are those of the {entitlements.entitlements.trial_capped_to} plan.
          Your plan's full limits apply from your first payment.
        </p>
      )}

      {vehicle ? (
        <section className="space-y-2">
          <h2 className="text-base font-semibold text-gray-900">Usage</h2>
          <div className="space-y-1">
            <UsageBadge limit="vehicles" />
            <UsageBadge limit="users" />
          </div>
        </section>
      ) : (
      <section className="space-y-2">
        <div className="flex items-center justify-between">
          <h2 className="text-base font-semibold text-gray-900">Shops</h2>
          <button
            type="button"
            onClick={() => setAdding(true)}
            disabled={shopsFull}
            title={shopsFull && shopsMax !== null ? limitFullText('shops', shopsMax) : undefined}
            className="inline-flex items-center gap-1.5 rounded-xl bg-primary-600 px-4 h-10 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50 disabled:cursor-not-allowed"
          >
            <Plus size={16} aria-hidden="true" /> Add shop
          </button>
        </div>
        <UsageBadge limit="shops" />
        <div className="rounded-2xl border border-warm-200 bg-white">
          <DataTable<Location>
            isLoading={shops.isLoading}
            data={shops.data ?? []}
            emptyMessage="No shops yet."
            columns={[
              { key: 'name', header: 'Name' },
              { key: 'type', header: 'Type', render: (l) => (l.type === 'store' ? 'Store' : 'Shop') },
            ]}
          />
        </div>
      </section>
      )}

      {!vehicle && adding && <AddShopDialog onClose={() => setAdding(false)} />}
    </div>
  )
}
