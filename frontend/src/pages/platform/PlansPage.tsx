import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { BUSINESS_TYPES, BUSINESS_TYPE_LABEL, platformApi, type BusinessType } from '@/api/platform'
import PlanCard from '@/components/platform/PlanCard'
import { inputClass } from '@/components/platform/platformUi'

export default function PlansPage() {
  const [type, setType] = useState<BusinessType | ''>('')
  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform', 'plans'],
    queryFn: () => platformApi.plans().then((r) => r.data.data),
  })

  return (
    <div className="space-y-4">
      <div>
        <h1 className="text-xl font-bold text-gray-900">Plans</h1>
        <p className="text-sm text-gray-500">Changes apply to new payments; past entries keep their amounts.</p>
      </div>
      <div className="space-y-1.5">
        <label htmlFor="plan-type" className="block text-sm font-medium text-gray-700">Type</label>
        <select id="plan-type" value={type} onChange={(e) => setType(e.target.value as BusinessType | '')} className={`${inputClass} w-44`}>
          <option value="">All</option>
          {BUSINESS_TYPES.map((t) => <option key={t} value={t}>{BUSINESS_TYPE_LABEL[t]}</option>)}
        </select>
      </div>
      {isError ? (
        <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
          Could not load plans.{' '}
          <button type="button" onClick={() => refetch()} className="font-semibold underline">Try again</button>
        </div>
      ) : isLoading ? (
        <p className="text-sm text-gray-500">Loading…</p>
      ) : (
        <div className="grid gap-4 lg:grid-cols-3">
          {(data ?? []).filter((p) => !type || (p.business_type ?? 'retail') === type).map((p) => <PlanCard key={p.id} plan={p} />)}
        </div>
      )}
    </div>
  )
}
