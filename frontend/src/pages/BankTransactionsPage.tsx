import { useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { Link, useSearchParams } from 'react-router-dom'
import { ArrowLeft, Landmark, Minus, Plus } from 'lucide-react'
import { bankApi, type BankDirection } from '@/api/bank'
import RecordBankEntryModal, { type BankEntryKind } from '@/components/RecordBankEntryModal'

function fmtTzs(value: string | number) {
  return `TZS ${Number(value).toLocaleString('en-US')}`
}

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
/** The default range, worked out when the page opens (not when the module first loads). */
function defaultRange(): { from: string; to: string } {
  const today = new Date()
  return { from: iso(new Date(today.getFullYear(), today.getMonth() - 2, 1)), to: iso(today) }
}

const DIRECTIONS: { value: BankDirection; label: string }[] = [
  { value: 'all', label: 'All' },
  { value: 'in', label: 'Money in' },
  { value: 'out', label: 'Money out' },
]

/** All bank movements (verified deposits and withdrawals), filtered by date range and direction. */
export default function BankTransactionsPage() {
  const [from, setFrom] = useState(() => defaultRange().from)
  const [to, setTo] = useState(() => defaultRange().to)
  const [direction, setDirection] = useState<BankDirection>('all')
  const [page, setPage] = useState(1)
  // ?record=deposit|withdrawal (from the dashboard card) opens that form on arrival.
  const [params, setParams] = useSearchParams()
  const recordParam = params.get('record')
  const [form, setForm] = useState<BankEntryKind | null>(recordParam === 'deposit' || recordParam === 'withdrawal' ? recordParam : null)
  const closeForm = () => {
    setForm(null)
    if (params.has('record')) { params.delete('record'); setParams(params, { replace: true }) }
  }

  const rangeOk = !!from && !!to && from <= to
  const { data, isLoading, isError } = useQuery({
    queryKey: ['bank-transactions', from, to, direction, page],
    queryFn: () => bankApi.transactions({ from, to, direction, page }).then(r => r.data),
    enabled: rangeOk,
    placeholderData: keepPreviousData,
  })
  const { data: summary } = useQuery({
    queryKey: ['bank-summary'],
    queryFn: () => bankApi.summary().then(r => r.data.data),
  })

  const rows = data?.data ?? []
  const meta = data?.meta
  const resetPage = <T,>(set: (v: T) => void) => (v: T) => { set(v); setPage(1) }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link to="/" className="mb-1 inline-flex items-center gap-1 text-xs text-gray-500 hover:text-gray-700">
            <ArrowLeft size={12} /> Dashboard
          </Link>
          <h1 className="flex items-center gap-2 text-xl font-bold text-gray-900"><Landmark size={20} /> Bank Transactions</h1>
          {summary && (
            <p className="text-sm text-gray-500">
              Current amount <span className={`font-semibold ${Number(summary.current_amount) < 0 ? 'text-red-600' : 'text-gray-900'}`}>{fmtTzs(summary.current_amount)}</span>
            </p>
          )}
        </div>
        <div className="flex flex-wrap gap-2">
          <button
            onClick={() => setForm('deposit')}
            className="flex items-center gap-1 rounded-md border border-green-600 px-4 h-10 text-sm font-medium text-green-700 hover:bg-green-50"
          >
            <Plus size={14} /> Record deposit
          </button>
          <button
            onClick={() => setForm('withdrawal')}
            className="flex items-center gap-1 rounded-md bg-primary-600 px-4 h-10 text-sm font-medium text-white hover:bg-primary-700"
          >
            <Minus size={14} /> Record withdrawal
          </button>
        </div>
      </div>

      <div className="flex flex-wrap items-end gap-3 rounded-xl border border-warm-200 bg-white p-4">
        <div>
          <label htmlFor="bt-from" className="block text-xs font-medium text-gray-500 mb-1">From</label>
          <input id="bt-from" type="date" value={from} max={to || undefined} onChange={e => resetPage(setFrom)(e.target.value)}
            className="rounded-md border border-gray-300 h-9 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
        <div>
          <label htmlFor="bt-to" className="block text-xs font-medium text-gray-500 mb-1">To</label>
          <input id="bt-to" type="date" value={to} min={from || undefined} onChange={e => resetPage(setTo)(e.target.value)}
            className="rounded-md border border-gray-300 h-9 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
        <div>
          <span className="block text-xs font-medium text-gray-500 mb-1">Show</span>
          <div className="inline-flex rounded-md border border-gray-300 p-0.5" role="group" aria-label="Transaction type">
            {DIRECTIONS.map(d => (
              <button
                key={d.value}
                aria-pressed={direction === d.value}
                onClick={() => resetPage(setDirection)(d.value)}
                className={`h-8 rounded px-3 text-sm ${direction === d.value ? 'bg-primary-600 text-white' : 'text-gray-600 hover:bg-gray-50'}`}
              >
                {d.label}
              </button>
            ))}
          </div>
        </div>
      </div>

      {!rangeOk && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">Choose a From date on or before the To date.</p>}

      {meta && (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <div className="rounded-xl border border-warm-200 bg-white p-4">
            <p className="text-xs text-gray-500">Money in (range)</p>
            <p className="mt-1 text-lg font-bold text-green-700">{fmtTzs(meta.money_in)}</p>
          </div>
          <div className="rounded-xl border border-warm-200 bg-white p-4">
            <p className="text-xs text-gray-500">Money out (range)</p>
            <p className="mt-1 text-lg font-bold text-red-600">{fmtTzs(meta.money_out)}</p>
          </div>
          <div className="rounded-xl border border-warm-200 bg-white p-4">
            <p className="text-xs text-gray-500">Net (range)</p>
            <p className={`mt-1 text-lg font-bold ${Number(meta.net) < 0 ? 'text-red-600' : 'text-gray-900'}`}>{fmtTzs(meta.net)}</p>
          </div>
        </div>
      )}

      <div className="overflow-x-auto rounded-xl border border-warm-200 bg-white">
        <table className="w-full text-sm">
          <thead className="bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-500">
            <tr>
              <th className="px-4 py-2 font-medium">Date</th>
              <th className="px-4 py-2 font-medium">Type</th>
              <th className="px-4 py-2 font-medium">Details</th>
              <th className="px-4 py-2 font-medium">Shop</th>
              <th className="px-4 py-2 font-medium">Recorded by</th>
              <th className="px-4 py-2 text-right font-medium">Amount</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {rows.map(t => (
              <tr key={`${t.direction}-${t.id}`}>
                <td className="whitespace-nowrap px-4 py-2 text-gray-500">{t.date}</td>
                <td className="px-4 py-2">
                  <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${t.direction === 'in' ? 'bg-green-50 text-green-700' : 'bg-red-50 text-red-700'}`}>
                    {t.direction === 'in' ? 'Money in' : 'Money out'}
                  </span>
                </td>
                <td className="px-4 py-2 text-gray-800">
                  {t.description}
                  {t.source === 'manual' && <span className="ml-2 text-xs text-gray-400">Recorded deposit</span>}
                  {t.slip_reference && <span className="ml-2 text-xs text-gray-400">Slip {t.slip_reference}</span>}
                </td>
                <td className="px-4 py-2 text-gray-600">{t.location_name ?? '—'}</td>
                <td className="px-4 py-2 text-gray-600">{t.by_name ?? '—'}</td>
                <td className={`whitespace-nowrap px-4 py-2 text-right font-medium ${t.direction === 'in' ? 'text-green-700' : 'text-red-600'}`}>
                  {t.direction === 'in' ? '+' : '−'}{fmtTzs(t.amount)}
                </td>
              </tr>
            ))}
            {rangeOk && !isLoading && !isError && rows.length === 0 && (
              <tr><td colSpan={6} className="px-4 py-8 text-center text-gray-400">No transactions in this range.</td></tr>
            )}
            {isLoading && <tr><td colSpan={6} className="px-4 py-8 text-center text-gray-400">Loading…</td></tr>}
            {isError && <tr><td colSpan={6} className="px-4 py-8 text-center text-red-600">Could not load transactions.</td></tr>}
          </tbody>
        </table>
      </div>

      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between text-sm text-gray-600">
          <span>Page {meta.current_page} of {meta.last_page} · {meta.total} transactions</span>
          <div className="flex gap-2">
            <button disabled={page <= 1} onClick={() => setPage(p => p - 1)} className="rounded-md border border-gray-200 px-3 h-8 disabled:opacity-40 hover:bg-gray-50">Previous</button>
            <button disabled={page >= meta.last_page} onClick={() => setPage(p => p + 1)} className="rounded-md border border-gray-200 px-3 h-8 disabled:opacity-40 hover:bg-gray-50">Next</button>
          </div>
        </div>
      )}

      {form && <RecordBankEntryModal kind={form} onClose={closeForm} />}
    </div>
  )
}
