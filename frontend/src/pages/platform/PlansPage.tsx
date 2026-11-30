import { useQuery } from '@tanstack/react-query'
import { platformApi } from '@/api/platform'
import PlanCard from '@/components/platform/PlanCard'

export default function PlansPage() {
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
      {isError ? (
        <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
          Could not load plans.{' '}
          <button type="button" onClick={() => refetch()} className="font-semibold underline">Try again</button>
        </div>
      ) : isLoading ? (
        <p className="text-sm text-gray-500">Loading…</p>
      ) : (
        <div className="grid gap-4 lg:grid-cols-3">
          {(data ?? []).map((p) => <PlanCard key={p.id} plan={p} />)}
        </div>
      )}
    </div>
  )
}
