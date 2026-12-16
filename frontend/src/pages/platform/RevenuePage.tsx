import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { platformApi, type RevenueFilters, type RevenuePayment } from '@/api/platform'
import DataTable from '@/components/ui/DataTable'
import { PAYMENT_METHOD_LABEL, fmtTzs, inputClass } from '@/components/platform/platformUi'

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

/** "2025-12" -> "Dec 2025" */
function monthLabel(ym: string): string {
  const [y, m] = ym.split('-')
  return `${MONTHS[Number(m) - 1] ?? m} ${y}`
}

function fmtAxis(v: number): string {
  if (v >= 1_000_000) return `${+(v / 1_000_000).toFixed(1)}M`
  if (v >= 1_000) return `${Math.round(v / 1_000)}K`
  return String(v)
}

/** Days until the end date; negative means the business is in its grace period. */
function daysLeftLabel(days: number): string {
  if (days < 0) return `ended ${-days} ${days === -1 ? 'day' : 'days'} ago (grace)`
  if (days === 0) return 'ends today'
  return `${days} ${days === 1 ? 'day' : 'days'} left`
}

export default function RevenuePage() {
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [businessId, setBusinessId] = useState('')
  const [page, setPage] = useState(1)

  const filters: RevenueFilters = {
    ...(from ? { from } : {}),
    ...(to ? { to } : {}),
    ...(businessId ? { business_id: Number(businessId) } : {}),
    ...(page > 1 ? { page } : {}),
  }

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['platform', 'revenue', filters],
    queryFn: () => platformApi.revenue(filters).then((r) => r.data.data),
    placeholderData: (prev) => prev,
  })
  const { data: businesses } = useQuery({
    queryKey: ['platform', 'businesses', {}],
    queryFn: () => platformApi.businesses().then((r) => r.data.data),
  })

  if (isError) {
    return (
      <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
        Could not load revenue.{' '}
        <button type="button" onClick={() => refetch()} className="font-semibold underline">Try again</button>
      </div>
    )
  }

  const chart = (data?.by_month ?? []).map((m) => ({ label: monthLabel(m.month), amount: m.amount }))
  const tiles = [
    { label: 'This month', value: data?.totals.this_month },
    { label: 'Last month', value: data?.totals.last_month },
    { label: 'This year', value: data?.totals.this_year },
  ]

  return (
    <div className="space-y-6">
      <h1 className="text-xl font-bold text-gray-900">Revenue</h1>

      <div className="grid gap-3 sm:grid-cols-3">
        {tiles.map((t) => (
          <div key={t.label} className="rounded-2xl border border-warm-200 bg-white p-4">
            <p className="text-sm text-gray-500">{t.label}</p>
            <p className="mt-1 text-xl font-bold text-gray-900">{isLoading ? '…' : fmtTzs(t.value ?? 0)}</p>
          </div>
        ))}
      </div>

      <section className="rounded-2xl border border-warm-200 bg-white p-4">
        <h2 className="mb-3 text-base font-semibold text-gray-900">Last 12 months</h2>
        <div role="img" aria-label="Bar chart of monthly revenue for the last 12 months">
          <ResponsiveContainer width="100%" height={280}>
            <BarChart data={chart} margin={{ top: 4, right: 16, left: 8, bottom: 4 }}>
              <CartesianGrid strokeDasharray="3 3" stroke="#f0f0f0" />
              <XAxis dataKey="label" tick={{ fontSize: 11, fill: '#6b7280' }} />
              <YAxis tick={{ fontSize: 11, fill: '#6b7280' }} tickFormatter={fmtAxis} width={48} />
              <Tooltip formatter={(v) => [fmtTzs(Number(v)), 'Revenue']} contentStyle={{ fontSize: 12, borderRadius: 8 }} />
              <Bar dataKey="amount" name="Revenue" fill="#6366f1" radius={[4, 4, 0, 0]} />
            </BarChart>
          </ResponsiveContainer>
        </div>
        <table aria-label="Revenue by month" className="sr-only">
          <thead><tr><th>Month</th><th>Revenue</th></tr></thead>
          <tbody>
            {chart.map((m) => (
              <tr key={m.label}><td>{m.label}</td><td>{fmtTzs(m.amount)}</td></tr>
            ))}
          </tbody>
        </table>
      </section>

      <section className="space-y-3">
        <h2 className="text-base font-semibold text-gray-900">Payments</h2>
        <div className="flex flex-wrap items-end gap-4">
          <div className="space-y-1.5">
            <label htmlFor="rev-from" className="block text-sm font-medium text-gray-700">From</label>
            <input id="rev-from" type="date" value={from} max={to || undefined} onChange={(e) => { setFrom(e.target.value); setPage(1) }} className={`${inputClass} w-44`} />
          </div>
          <div className="space-y-1.5">
            <label htmlFor="rev-to" className="block text-sm font-medium text-gray-700">To</label>
            <input id="rev-to" type="date" value={to} min={from || undefined} onChange={(e) => { setTo(e.target.value); setPage(1) }} className={`${inputClass} w-44`} />
          </div>
          <div className="space-y-1.5">
            <label htmlFor="rev-biz" className="block text-sm font-medium text-gray-700">Business</label>
            <select id="rev-biz" value={businessId} onChange={(e) => { setBusinessId(e.target.value); setPage(1) }} className={`${inputClass} w-56`}>
              <option value="">All businesses</option>
              {(businesses ?? []).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
          </div>
        </div>
        <div className="rounded-2xl border border-warm-200 bg-white">
          <DataTable<RevenuePayment>
            isLoading={isLoading}
            data={data?.payments ?? []}
            emptyMessage="No payments found."
            columns={[
              { key: 'paid_at', header: 'Date' },
              { key: 'business', header: 'Business', render: (p) => p.business.name },
              { key: 'type', header: 'Type', render: (p) => <span className="capitalize">{p.type}</span> },
              { key: 'amount', header: 'Amount', render: (p) => fmtTzs(p.amount) },
              { key: 'method', header: 'Method', render: (p) => (p.payment_method ? PAYMENT_METHOD_LABEL[p.payment_method] : '—') },
              { key: 'ref', header: 'Reference', render: (p) => p.payment_reference ?? '—' },
            ]}
          />
        </div>
        {data?.payments_meta && data.payments_meta.last_page > 1 && (
          <div className="flex items-center justify-end gap-2 text-sm text-gray-600">
            <button type="button" disabled={page <= 1} onClick={() => setPage((p) => p - 1)} className="rounded-lg border border-gray-300 px-3 h-9 disabled:opacity-50">Previous</button>
            <span>Page {data.payments_meta.current_page} of {data.payments_meta.last_page} ({data.payments_meta.total} payments)</span>
            <button type="button" disabled={page >= data.payments_meta.last_page} onClick={() => setPage((p) => p + 1)} className="rounded-lg border border-gray-300 px-3 h-9 disabled:opacity-50">Next</button>
          </div>
        )}
      </section>

      <section className="space-y-3">
        <h2 className="text-base font-semibold text-gray-900">Expiring soon</h2>
        {(data?.expiring ?? []).length === 0 ? (
          <p className="text-sm text-gray-500">No businesses expiring in the next 30 days.</p>
        ) : (
          <ul aria-label="Expiring soon" className="divide-y divide-warm-200 rounded-2xl border border-warm-200 bg-white">
            {(data?.expiring ?? []).map((e) => (
              <li key={e.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
                <Link to={`/platform/businesses/${e.id}`} className="font-medium text-primary-700 hover:underline">{e.name}</Link>
                <span className="text-gray-600">
                  Ends {e.ends_at} · {daysLeftLabel(e.days_left)}
                </span>
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  )
}
