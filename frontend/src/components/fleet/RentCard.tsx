import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { secondaryButton } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'
import { fmtMoney, fmtRent, rentApi, type AssignmentWithoutAgreement } from '@/api/rent'
import AddAgreementDialog from '@/pages/rent/AddAgreementDialog'

/** Rent for one driver or one vehicle: the current agreement, a prompt when an open assignment has none, and past arrears. */
export default function RentCard({ driverId, vehicleId }: { driverId?: number; vehicleId?: number }) {
  const { can } = usePermissions()
  const canView = can('rent.view')
  const [adding, setAdding] = useState<AssignmentWithoutAgreement | null>(null)

  const params = driverId ? { driver_id: driverId } : { vehicle_id: vehicleId }
  const { data } = useQuery({
    queryKey: ['rent', 'agreements', 'card', params],
    queryFn: () => rentApi.listAgreements({ status: 'all', ...params }).then(r => r.data),
    enabled: canView,
  })

  if (!canView || !data) return null

  const current = data.data.find(r => r.status === 'active') ?? null
  const past = data.data.filter(r => r.status === 'ended')
  // without_agreement is not narrowed by driver/vehicle on the server, so match it here.
  const missing = data.without_agreement.find(m => (driverId ? m.driver?.id === driverId : m.vehicle?.id === vehicleId)) ?? null

  return (
    <section className="rounded-2xl border border-warm-200 bg-white p-4">
      <h2 className="mb-2 text-sm font-semibold text-gray-900">Rent</h2>
      {current ? (
        <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
          <div className="space-y-0.5">
            <p className="font-medium text-gray-900">{fmtRent(current.current_term)}</p>
            <p className="text-gray-600">
              {driverId ? current.vehicle?.plate_number : current.driver?.full_name} · since {current.starts_on}
            </p>
          </div>
          <div className="flex items-center gap-4">
            <span className={current.arrears > 0 ? 'font-semibold text-red-600' : 'text-gray-700'}>Arrears {fmtMoney(current.arrears)}</span>
            {current.ahead > 0 && <span className="text-gray-700">Ahead {fmtMoney(current.ahead)}</span>}
            <Link to={`/rent/${current.id}`} className="text-primary-700 hover:underline">View rent</Link>
          </div>
        </div>
      ) : missing ? (
        <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
          <p className="text-gray-600">No rent agreement</p>
          {can('rent.manage') && <button type="button" onClick={() => setAdding(missing)} className={secondaryButton}>Add agreement</button>}
        </div>
      ) : (
        <p className="text-sm text-gray-400">No current rent.</p>
      )}

      {past.length > 0 && (
        <ul className="mt-3 divide-y divide-warm-100 border-t border-warm-100 text-sm">
          {past.map(p => (
            <li key={p.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
              <Link to={`/rent/${p.id}`} className="text-primary-700 hover:underline">
                {driverId ? p.vehicle?.plate_number : p.driver?.full_name} · {p.starts_on} to {p.ends_on}
              </Link>
              <span className={p.arrears > 0 ? 'font-semibold text-red-600' : 'text-gray-500'}>
                {p.arrears > 0 ? `Owes ${fmtMoney(p.arrears)}` : 'Settled'}
              </span>
            </li>
          ))}
        </ul>
      )}

      {adding && <AddAgreementDialog assignment={adding} onClose={() => setAdding(null)} />}
    </section>
  )
}
