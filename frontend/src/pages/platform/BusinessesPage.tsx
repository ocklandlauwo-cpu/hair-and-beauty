import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Pencil, Plus } from 'lucide-react'
import { BUSINESS_TYPES, BUSINESS_TYPE_LABEL, businessTypeLabel, platformApi, type BusinessFilters, type BusinessType, type PlatformBusiness } from '@/api/platform'
import DataTable from '@/components/ui/DataTable'
import { STATUS_OPTIONS, StatusBadge, inputClass, primaryButton } from '@/components/platform/platformUi'
import EditBusinessDialog from '@/components/platform/EditBusinessDialog'
import type { AccessStatus } from '@/types'

export default function BusinessesPage() {
  const [status, setStatus] = useState<AccessStatus | ''>('')
  const [type, setType] = useState<BusinessType | ''>('')
  const [expiring, setExpiring] = useState(false)
  const [editing, setEditing] = useState<number | null>(null)

  const filters: BusinessFilters = {
    ...(status ? { status } : {}),
    ...(type ? { type } : {}),
    ...(expiring ? { expiring_within: 30 } : {}),
  }

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform', 'businesses', filters],
    queryFn: () => platformApi.businesses(filters).then((r) => r.data.data),
  })

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-bold text-gray-900">Businesses</h1>
        <Link to="/platform/businesses/new" className={`${primaryButton} inline-flex items-center gap-1.5`}>
          <Plus size={16} /> New business
        </Link>
      </div>

      <div className="flex flex-wrap items-end gap-4">
        <div className="space-y-1.5">
          <label htmlFor="biz-status" className="block text-sm font-medium text-gray-700">Status</label>
          <select
            id="biz-status"
            value={status}
            onChange={(e) => setStatus(e.target.value as AccessStatus | '')}
            className={`${inputClass} w-44`}
          >
            <option value="">All</option>
            {STATUS_OPTIONS.map((o) => (
              <option key={o.value} value={o.value}>{o.label}</option>
            ))}
          </select>
        </div>
        <div className="space-y-1.5">
          <label htmlFor="biz-type" className="block text-sm font-medium text-gray-700">Type</label>
          <select
            id="biz-type"
            value={type}
            onChange={(e) => setType(e.target.value as BusinessType | '')}
            className={`${inputClass} w-44`}
          >
            <option value="">All</option>
            {BUSINESS_TYPES.map((t) => (
              <option key={t} value={t}>{BUSINESS_TYPE_LABEL[t]}</option>
            ))}
          </select>
        </div>
        <label className="flex h-10 items-center gap-2 text-sm text-gray-700">
          <input type="checkbox" checked={expiring} onChange={(e) => setExpiring(e.target.checked)} />
          Expiring in 30 days
        </label>
      </div>

      {isError ? (
        <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
          Could not load businesses.{' '}
          <button type="button" onClick={() => refetch()} className="font-semibold underline">
            Try again
          </button>
        </div>
      ) : (
        <div className="rounded-2xl border border-warm-200 bg-white">
          <DataTable<PlatformBusiness>
            isLoading={isLoading}
            data={data ?? []}
            emptyMessage="No businesses found."
            columns={[
              {
                key: 'name',
                header: 'Name',
                render: (b) => (
                  <Link to={`/platform/businesses/${b.id}`} className="font-medium text-primary-700 hover:underline">
                    {b.name}
                  </Link>
                ),
              },
              { key: 'business_type', header: 'Type', render: (b) => businessTypeLabel(b) },
              { key: 'industry', header: 'Industry' },
              { key: 'owner_name', header: 'Owner', render: (b) => b.owner_name ?? '—' },
              { key: 'plan', header: 'Plan', render: (b) => b.plan?.name ?? '—' },
              { key: 'status', header: 'Status', render: (b) => <StatusBadge status={b.access.status} /> },
              { key: 'ends_at', header: 'Ends', render: (b) => b.access.ends_at ?? '—' },
              {
                key: 'days_left',
                header: 'Days left',
                render: (b) => (b.access.days_left === null ? '—' : String(b.access.days_left)),
              },
              {
                key: 'edit',
                header: '',
                render: (b) => (
                  <button
                    type="button"
                    onClick={() => setEditing(b.id)}
                    aria-label={`Edit ${b.name}`}
                    className="inline-flex items-center gap-1 rounded-lg border border-warm-200 px-2.5 h-8 text-sm text-gray-600 hover:bg-warm-50"
                  >
                    <Pencil size={13} /> Edit
                  </button>
                ),
              },
            ]}
          />
        </div>
      )}

      {editing !== null && <EditBusinessDialog businessId={editing} onClose={() => setEditing(null)} />}
    </div>
  )
}
