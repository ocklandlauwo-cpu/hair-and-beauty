import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { ArrowLeft } from 'lucide-react'
import { smsUsageLine } from '@/api/sms'
import { businessTypeLabel, platformApi, type PlatformBusinessUser } from '@/api/platform'
import DataTable from '@/components/ui/DataTable'
import Badge from '@/components/ui/Badge'
import { StatusBadge, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import BusinessDetailsCard from '@/components/platform/BusinessDetailsCard'
import LoginLinkCard from '@/components/platform/LoginLinkCard'
import ModulesUsageCard from '@/components/platform/ModulesUsageCard'
import LocationsCard from '@/components/platform/LocationsCard'
import EntriesTable from '@/components/platform/EntriesTable'
import RecordPaymentDialog from '@/components/platform/RecordPaymentDialog'
import AddAddonDialog from '@/components/platform/AddAddonDialog'
import EditBusinessDialog from '@/components/platform/EditBusinessDialog'
import AddDaysDialog from '@/components/platform/AddDaysDialog'
import LoginAsDialog from '@/components/platform/LoginAsDialog'

type DialogName = 'payment' | 'addon' | 'days' | 'login' | 'edit'

const ROLE_LABEL: Record<string, string> = { admin: 'Admin', store_keeper: 'Store keeper', seller: 'Seller', super_admin: 'Super Admin' }

export default function BusinessDetailPage() {
  const id = Number(useParams().id)
  const [dialog, setDialog] = useState<DialogName | null>(null)
  const close = () => setDialog(null)

  const business = useQuery({
    queryKey: ['platform', 'business', id],
    queryFn: () => platformApi.business(id).then((r) => r.data.data),
    enabled: Number.isFinite(id),
  })
  const plans = useQuery({
    queryKey: ['platform', 'plans'],
    queryFn: () => platformApi.plans().then((r) => r.data.data),
  })

  if (business.isLoading) return <div className="py-12 text-center text-sm text-gray-400">Loading…</div>
  if (business.isError || !business.data) {
    return (
      <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
        Could not load this business.{' '}
        <button type="button" onClick={() => business.refetch()} className="font-semibold underline">Try again</button>
      </div>
    )
  }

  const b = business.data
  const { access } = b
  const isVehicle = b.business_type === 'vehicle'

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex items-center gap-3">
          <Link to="/platform/businesses" aria-label="Back to businesses" className="text-gray-500 hover:text-gray-700">
            <ArrowLeft size={18} />
          </Link>
          <h1 className="text-xl font-bold text-gray-900">{b.name}</h1>
          <StatusBadge status={access.status} />
        </div>
        <div className="flex flex-wrap gap-2">
          <button type="button" onClick={() => setDialog('edit')} className={secondaryButton}>Edit</button>
          <button type="button" onClick={() => setDialog('payment')} className={primaryButton}>Record payment</button>
          <button type="button" onClick={() => setDialog('addon')} className={secondaryButton}>Add add-on</button>
          <button type="button" onClick={() => setDialog('days')} className={secondaryButton}>Add days</button>
          <button type="button" onClick={() => setDialog('login')} className={secondaryButton}>Log in as</button>
        </div>
      </div>

      <section className="rounded-2xl border border-warm-200 bg-white p-5">
        <dl className="grid grid-cols-2 gap-4 text-sm sm:grid-cols-5">
          <div><dt className="text-gray-500">Type</dt><dd className="font-semibold text-gray-900">{businessTypeLabel(b)}</dd></div>
          <div><dt className="text-gray-500">Plan</dt><dd className="font-semibold text-gray-900">{b.plan?.name ?? '—'}</dd></div>
          <div><dt className="text-gray-500">Ends</dt><dd data-testid="ends-at" className="font-semibold text-gray-900">{access.ends_at ?? '—'}</dd></div>
          <div><dt className="text-gray-500">Grace until</dt><dd className="font-semibold text-gray-900">{access.grace_ends_at ?? '—'}</dd></div>
          <div><dt className="text-gray-500">Days left</dt><dd className="font-semibold text-gray-900">{access.days_left ?? '—'}</dd></div>
        </dl>
      </section>

      <BusinessDetailsCard business={b} />

      <LoginLinkCard businessId={b.id} slug={b.slug} logoUrl={b.logo_url ?? null} />

      <section className="space-y-3">
        <h2 className="text-sm font-semibold uppercase tracking-wide text-gray-500">Users</h2>
        <DataTable<PlatformBusinessUser>
          data={b.users}
          emptyMessage="No users."
          columns={[
            { key: 'name', header: 'Name' },
            { key: 'login', header: 'Email / phone', render: (u) => u.email ?? u.phone ?? '—' },
            { key: 'role', header: 'Role', render: (u) => ROLE_LABEL[u.role] ?? u.role },
            {
              key: 'is_active',
              header: 'Active',
              render: (u) => <Badge variant={u.is_active ? 'success' : 'default'}>{u.is_active ? 'Yes' : 'No'}</Badge>,
            },
          ]}
        />
      </section>

      {isVehicle ? (
        <section className="space-y-3 rounded-2xl border border-warm-200 bg-white p-5">
          <h2 className="text-sm font-semibold uppercase tracking-wide text-gray-500">Usage</h2>
          <ul className="space-y-2 text-sm text-gray-800">
            {(['vehicles', 'users'] as const).map((k) => (
              <li key={k}>{`${k === 'vehicles' ? 'Vehicles' : 'Users'} ${b.limits[k]?.used ?? 0} / ${b.limits[k]?.max ?? 'unlimited'}`}</li>
            ))}
          </ul>
        </section>
      ) : (
        <ModulesUsageCard key={b.modules.join()} businessId={b.id} modules={b.modules} limits={b.limits} />
      )}

      {b.sms && (
        <section className="space-y-1 rounded-2xl border border-warm-200 bg-white p-5">
          <h2 className="text-sm font-semibold uppercase tracking-wide text-gray-500">SMS</h2>
          <p className="text-sm text-gray-800">{smsUsageLine(b.sms)}</p>
        </section>
      )}

      {!isVehicle && <LocationsCard businessId={b.id} locations={b.locations} />}

      <section className="space-y-3">
        <h2 className="text-sm font-semibold uppercase tracking-wide text-gray-500">Subscription history</h2>
        <EntriesTable businessId={b.id} entries={b.entries} plans={plans.data ?? []} />
      </section>

      {dialog === 'payment' && <RecordPaymentDialog businessId={b.id} currentPlanId={b.plan?.id ?? null} businessType={b.business_type ?? 'retail'} onClose={close} />}
      {dialog === 'edit' && <EditBusinessDialog businessId={b.id} onClose={close} />}
      {dialog === 'addon' && <AddAddonDialog businessId={b.id} businessType={b.business_type ?? 'retail'} smsPack={b.sms_pack} onClose={close} />}
      {dialog === 'days' && <AddDaysDialog businessId={b.id} onClose={close} />}
      {dialog === 'login' && <LoginAsDialog businessId={b.id} businessActive={b.is_active} users={b.users} onClose={close} />}
    </div>
  )
}
