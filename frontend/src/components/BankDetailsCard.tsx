import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router-dom'
import { Landmark, Minus, Plus } from 'lucide-react'
import { bankApi } from '@/api/bank'

function fmtTzs(value: string | number) {
  return `TZS ${Number(value).toLocaleString('en-US')}`
}

/** Dashboard bank card: totals and the three latest withdrawals; everything else is on /bank. */
export default function BankDetailsCard() {
  const { data } = useQuery({
    queryKey: ['bank-summary'],
    queryFn: () => bankApi.summary().then(r => r.data.data),
  })
  const recent = (data?.recent_withdrawals ?? []).slice(0, 3)

  return (
    <div className="rounded-2xl border border-warm-200 bg-white p-5 shadow-sm">
      <div className="flex items-center justify-between gap-3">
        <h2 className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-gray-400">
          <Landmark size={14} /> Bank Details
        </h2>
        <div className="flex flex-wrap gap-2">
          <Link
            to="/bank?record=deposit"
            className="flex items-center gap-1 rounded-md border border-gray-200 px-3 h-8 text-xs font-medium text-green-700 hover:bg-gray-50"
          >
            <Plus size={12} /> Record deposit
          </Link>
          <Link
            to="/bank?record=withdrawal"
            className="flex items-center gap-1 rounded-md border border-gray-200 px-3 h-8 text-xs font-medium text-gray-600 hover:bg-gray-50"
          >
            <Minus size={12} /> Record withdrawal
          </Link>
        </div>
      </div>

      <div className="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
        <div>
          <p className="text-xs text-gray-500">Current Amount</p>
          <p className={`mt-1 text-2xl font-extrabold ${Number(data?.current_amount ?? 0) < 0 ? 'text-red-600' : 'text-gray-900'}`}>
            {fmtTzs(data?.current_amount ?? 0)}
          </p>
        </div>
        <div>
          <p className="text-xs text-gray-500">Money In</p>
          <p className="mt-1 text-lg font-bold text-green-700">{fmtTzs(data?.money_in ?? 0)}</p>
          <p className="text-xs text-gray-400">verified sales deposits &amp; recorded deposits</p>
        </div>
        <div>
          <p className="text-xs text-gray-500">Money Out</p>
          <p className="mt-1 text-lg font-bold text-red-600">{fmtTzs(data?.money_out ?? 0)}</p>
          <p className="text-xs text-gray-400">recorded withdrawals</p>
        </div>
      </div>

      {recent.length > 0 && (
        <div className="mt-4 border-t border-gray-100 pt-3">
          <div className="mb-2 flex items-center justify-between">
            <p className="text-xs font-medium text-gray-500">Recent withdrawals</p>
            <Link to="/bank" className="text-xs font-medium text-primary-600 hover:underline">View all transactions</Link>
          </div>
          <ul className="space-y-1">
            {recent.map(w => (
              <li key={w.id} className="flex justify-between gap-3 text-sm">
                <span className="min-w-0 truncate text-gray-700">
                  <span className="text-gray-400">{w.withdrawal_date}</span> · {w.reason}
                </span>
                <span className="shrink-0 font-medium text-red-600">−{fmtTzs(w.amount)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}
    </div>
  )
}
