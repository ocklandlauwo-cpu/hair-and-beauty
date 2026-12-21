import { useState, type ReactNode } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { dashboardApi, type ShopBreakdown, type StationeryDashboard, type TopShop } from '@/api/dashboard'
import { newsApi } from '@/api/news'
import { useAuth } from '@/contexts/AuthContext'
import { useEntitlements } from '@/hooks/useEntitlements'
import StatCard from '@/components/ui/StatCard'
import BankDetailsCard from '@/components/BankDetailsCard'

function fmtTzs(value: string | number) {
  return `TZS ${Number(value).toLocaleString('en-US')}`
}

// ── Breakdown card: total + per-shop list ──────────────────────────────────
interface BreakdownCardProps {
  label: string
  total: string
  shops: ShopBreakdown[]
  isCurrency?: boolean
  colorNegative?: boolean
  children?: ReactNode
}

function BreakdownCard({ label, total, shops, isCurrency = true, colorNegative = false, children }: BreakdownCardProps) {
  const totalNum = Number(total)
  const isNeg = colorNegative && totalNum < 0

  return (
    <div className="rounded-2xl border border-warm-200 bg-white p-5 shadow-sm flex flex-col">
      <p className="text-xs font-semibold uppercase tracking-wide text-gray-400">{label}</p>
      <p className={`mt-2 text-2xl font-extrabold ${isNeg ? 'text-red-600' : 'text-gray-900'}`}>
        {isCurrency ? fmtTzs(totalNum) : totalNum.toLocaleString('en-US')}
      </p>

      {shops.length > 0 && (
        <div className="mt-3 space-y-1.5 border-t border-gray-100 pt-3">
          {shops.map(s => {
            const shopNum = Number(s.total)
            const shopNeg = colorNegative && shopNum < 0
            return (
              <div key={s.location_id} className="flex items-center justify-between gap-2">
                <span className="text-xs text-gray-500 truncate">{s.location_name}</span>
                <span className={`text-xs font-semibold shrink-0 ${shopNeg ? 'text-red-500' : 'text-gray-700'}`}>
                  {isCurrency ? shopNum.toLocaleString('en-US') : shopNum}
                </span>
              </div>
            )
          })}
        </div>
      )}
      {children}
    </div>
  )
}

// ── Top shops of the month (1st–4th, accumulated sales) ────────────────────────────────────
const RANK_LABEL = ['1st', '2nd', '3rd', '4th']

export function TopShopsList({ shops }: { shops: TopShop[] }) {
  return (
    <div className="mt-3 border-t border-gray-100 pt-3">
      <p className="text-xs font-semibold uppercase tracking-wide text-gray-400">Top Shops This Month</p>
      {shops.length === 0 ? (
        <p className="mt-3 text-xs text-gray-500">No sales recorded this month yet.</p>
      ) : (
        <ol className="mt-3 space-y-1.5">
          {shops.map(s => (
            <li key={s.location_id} className="flex items-center justify-between gap-2">
              <span className="flex items-center gap-2 min-w-0">
                <span
                  className={`shrink-0 rounded-full px-2 py-0.5 text-[11px] font-bold ${
                    s.rank === 1 ? 'bg-primary-600 text-white' : 'bg-warm-100 text-gray-700'
                  }`}
                >
                  {RANK_LABEL[s.rank - 1] ?? `${s.rank}th`}
                </span>
                <span className="text-sm text-gray-800 truncate">{s.name}</span>
              </span>
              <span className="text-sm font-semibold text-gray-900 shrink-0">
                {fmtTzs(s.total)}
              </span>
            </li>
          ))}
        </ol>
      )}
    </div>
  )
}

export function TopShopsCard({ shops }: { shops: TopShop[] }) {
  return (
    <div className="rounded-2xl border border-warm-200 bg-white px-5 pb-5 pt-2 shadow-sm">
      <TopShopsList shops={shops} />
    </div>
  )
}

// ── Page ──────────────────────────────────────────────────────────────────
/** Stationery: products and services apart (line totals before sale discounts), and services by activity. */
export function StationerySection({ data }: { data: StationeryDashboard }) {
  const rows = data.services_by_activity_month
  return (
    <section aria-label="Products and services" className="space-y-4">
      <h2 className="mt-2 text-sm font-semibold text-gray-700">Products and services</h2>
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-4">
        <StatCard label="Products Today" value={fmtTzs(data.today.products)} />
        <StatCard label="Services Today" value={fmtTzs(data.today.services)} />
        <StatCard label="Products This Month" value={fmtTzs(data.this_month.products)} />
        <StatCard label="Services This Month" value={fmtTzs(data.this_month.services)} />
      </div>
      <div className="rounded-2xl border border-warm-200 bg-white p-5 shadow-sm">
        <p className="text-xs font-semibold uppercase tracking-wide text-gray-400">Services by activity — this month</p>
        {rows.length === 0 ? (
          <p className="mt-3 text-sm text-gray-400">No services sold this month.</p>
        ) : (
          <table className="mt-3 w-full text-sm">
            <thead>
              <tr className="text-xs text-gray-500">
                <th className="py-1 text-left font-medium">Activity</th>
                <th className="py-1 text-right font-medium">Jobs</th>
                <th className="py-1 text-right font-medium">Sales</th>
                <th className="py-1 text-right font-medium">Profit</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-100">
              {rows.map(r => (
                <tr key={r.activity}>
                  <td className="py-1.5 text-gray-800">{r.label}</td>
                  <td className="py-1.5 text-right text-gray-600">{r.lines}</td>
                  <td className="py-1.5 text-right text-gray-800">{fmtTzs(r.revenue)}</td>
                  <td className="py-1.5 text-right text-gray-800">{fmtTzs(r.profit)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
        <p className="mt-2 text-xs text-gray-400">Profit is the service price less the materials it used, at average cost.</p>
      </div>
      {data.orders && (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <StatCard label="Open Orders" value={data.orders.open} sub="confirmed or in progress" />
          <StatCard label="Orders Due or Late" value={data.orders.due} sub="deadline today or passed" />
          <StatCard label="Customer Debt" value={fmtTzs(data.orders.debt)} sub="completed orders not fully paid" />
        </div>
      )}
      {data.wastage && (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <StatCard label="Wastage to Approve" value={data.wastage.pending} sub="entries waiting for you" />
          <StatCard label="Wastage This Month" value={fmtTzs(data.wastage.this_month_cost)} sub="approved materials, at average cost" />
        </div>
      )}
      {data.counters && (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <StatCard label="Unaccounted Pages Today" value={data.counters.today_unaccounted_pages.toLocaleString('en-US')} sub="machine counters vs paid pages" />
          <StatCard label="Potential Value Today" value={fmtTzs(data.counters.today_value)} sub="not proof of loss" />
          <StatCard label="Readings to Review" value={data.counters.needs_review} sub="gaps over the tolerance" />
        </div>
      )}
      {data.equipment && (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <StatCard label="Equipment Value" value={fmtTzs(data.equipment.asset_value)} sub="book value of equipment in use" />
          <div className="rounded-2xl border border-warm-200 bg-white p-5 shadow-sm">
            <p className="text-xs font-semibold uppercase tracking-wide text-gray-400">Maintenance due</p>
            {data.equipment.maintenance_due.length === 0 ? (
              <p className="mt-2 text-sm text-gray-400">Nothing due in the next 7 days.</p>
            ) : (
              <ul className="mt-2 space-y-1 text-sm">
                {data.equipment.maintenance_due.map(m => (
                  <li key={m.asset_id} className="flex justify-between">
                    <span className="text-gray-800">{m.code} · {m.name}</span>
                    <span className={m.overdue ? 'font-medium text-red-600' : 'text-gray-600'}>{m.overdue ? 'overdue ' : ''}{m.next_due_on}</span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </div>
      )}
    </section>
  )
}

export default function DashboardPage() {
  const { user } = useAuth()
  const access = useEntitlements()
  // Admin shop picker: undefined = the server's default (all shops with consolidated_dashboard, else the first shop).
  const [shopParam, setShopParam] = useState<number | 'all' | undefined>(undefined)
  const [expandedNewsIds, setExpandedNewsIds] = useState<Set<number>>(new Set())

  const toggleNewsExpanded = (id: number) => {
    setExpandedNewsIds(prev => {
      const next = new Set(prev)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })
  }

  const { data: dashData, isLoading: dashLoading } = useQuery({
    queryKey: ['dashboard', shopParam ?? 'default'],
    queryFn: () => dashboardApi.get(shopParam).then(r => r.data.data),
    // Switching shop keeps the current figures (and the picker) on screen until the new ones arrive.
    placeholderData: keepPreviousData,
  })
  const hasDistribution = access.hasModule('distribution')
  const tracksExpiry = access.hasModule('expiry_tracking')

  const { data: newsData } = useQuery({
    queryKey: ['news'],
    queryFn: () => newsApi.list().then(r => r.data),
  })

  if (dashLoading) {
    return <div className="p-6 text-sm text-gray-500">Loading dashboard…</div>
  }

  const news = newsData?.data ?? []

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-xl font-semibold text-gray-900">
          Welcome, {user?.name}
        </h1>
        <p className="mt-1 text-sm text-gray-500 capitalize">
          {user?.role?.replace('_', ' ')} dashboard
        </p>
      </div>

      {/* ── Admin dashboard ─────────────────────────────────────────── */}
      {dashData?.role === 'admin' && (
        <div className="space-y-4">
          {(dashData.shops?.length ?? 0) > 0 && (
            <div className="flex items-center gap-2">
              <label htmlFor="dashboard-shop" className="text-sm font-medium text-gray-700">Shop</label>
              <select
                id="dashboard-shop"
                value={dashData.location_id == null ? 'all' : String(dashData.location_id)}
                onChange={e => setShopParam(e.target.value === 'all' ? 'all' : Number(e.target.value))}
                className="rounded-md border border-gray-300 h-9 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
              >
                {access.hasFeature('consolidated_dashboard') && <option value="all">All shops</option>}
                {dashData.shops!.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
              </select>
            </div>
          )}

          {access.hasFeature('bank_cash') && <BankDetailsCard />}

          {/* Sales + Profit breakdown cards (2 col) */}
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <BreakdownCard
              label="Sales Today"
              total={dashData.sales.today}
              shops={dashData.sales.today_by_shop}
            />
            <BreakdownCard
              label="Sales This Month"
              total={dashData.sales.this_month}
              shops={dashData.sales.this_month_by_shop}
            >
              <TopShopsList shops={dashData.sales.top_shops_month ?? []} />
            </BreakdownCard>
            <BreakdownCard
              label="Profit Today"
              total={dashData.profit.today}
              shops={dashData.profit.today_by_shop}
              colorNegative
            />
            <BreakdownCard
              label="Profit This Month"
              total={dashData.profit.this_month}
              shops={dashData.profit.this_month_by_shop}
              colorNegative
            />
            <BreakdownCard
              label="Expenses This Month"
              total={dashData.expenses.this_month}
              shops={dashData.expenses.this_month_by_shop}
            />
            <BreakdownCard
              label="Asset Value (Shops and Store)"
              total={(Number(dashData.asset_value.total) + Number(dashData.store_asset_value.total)).toFixed(2)}
              shops={[...dashData.asset_value.by_shop, ...dashData.store_asset_value.by_location]}
            />
          </div>

          {/* Simple count cards (3 col) */}
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
            {hasDistribution && <StatCard label="Pending Distributions" value={dashData.distributions.pending} />}
            {tracksExpiry && <StatCard label="Expiry Alerts" value={dashData.stock.expiry_alerts} sub="batches expiring in 60 days" />}
            <StatCard label="Low Stock Alerts" value={dashData.stock.low_stock_alerts} sub="< 30 days cover" />
          </div>

          {access.hasModule('saloon_center') && <>
          <h2 className="mt-2 text-sm font-semibold text-gray-700">Saloon Center</h2>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <BreakdownCard
              label="Sales Today"
              total={dashData.saloon.sales.today}
              shops={dashData.saloon.sales.today_by_shop}
            />
            <BreakdownCard
              label="Sales This Month"
              total={dashData.saloon.sales.this_month}
              shops={dashData.saloon.sales.this_month_by_shop}
            />
            <BreakdownCard
              label="Profit Today"
              total={dashData.saloon.profit.today}
              shops={dashData.saloon.profit.today_by_shop}
              colorNegative
            />
            <BreakdownCard
              label="Profit This Month"
              total={dashData.saloon.profit.this_month}
              shops={dashData.saloon.profit.this_month_by_shop}
              colorNegative
            />
            <BreakdownCard
              label="Expenses This Month"
              total={dashData.saloon.expenses.this_month}
              shops={dashData.saloon.expenses.this_month_by_shop}
            />
            <BreakdownCard
              label="Asset Value"
              total={dashData.saloon.asset_value.total}
              shops={dashData.saloon.asset_value.by_shop}
            />
          </div>
          </>}

          {dashData.stationery && <StationerySection data={dashData.stationery} />}
        </div>
      )}

      {/* ── Store-keeper dashboard ──────────────────────────────────── */}
      {dashData?.role === 'store_keeper' && (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
          {hasDistribution && <StatCard label="Pending Distributions" value={dashData.distributions.pending} />}
          {hasDistribution && <StatCard label="Distributions This Week" value={dashData.distributions.this_week} />}
          <StatCard label="Purchases This Month" value={dashData.purchases.this_month_count} />
          {tracksExpiry && <StatCard label="Expiry Alerts" value={dashData.stock.expiry_alerts} />}
          <StatCard label="Low Stock Alerts" value={dashData.stock.low_stock_alerts} />
        </div>
      )}

      {/* ── Seller dashboard ────────────────────────────────────────── */}
      {dashData?.role === 'seller' && (
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <StatCard label="Sales Today" value={fmtTzs(dashData.sales_today)} sub={`${dashData.sales_count_today} transactions`} />
          <StatCard label="Low Stock Items" value={dashData.low_stock_count} />
          <StatCard
            label="Attendance"
            value={dashData.attendance_today
              ? (dashData.attendance_today === 'clock_in' ? 'Clocked In' : 'Clocked Out')
              : 'Not recorded'}
          />
          <div className="sm:col-span-2">
            <TopShopsCard shops={dashData.top_shops_month ?? []} />
          </div>
        </div>
      )}

      {/* ── News feed ───────────────────────────────────────────────── */}
      {news.length > 0 && (
        <div>
          <h2 className="mb-3 text-sm font-semibold text-gray-700">Announcements</h2>
          <div className="space-y-3">
            {news.slice(0, 3).map(item => {
              const isExpanded = expandedNewsIds.has(item.id)
              const isLong = item.body.length > 120
              return (
              <div key={item.id} className="rounded-lg border border-gray-200 bg-white p-4">
                <h3 className="text-sm font-medium text-gray-900">{item.title}</h3>
                <p className={`mt-1 text-xs text-gray-500 ${isExpanded ? 'whitespace-pre-wrap' : 'line-clamp-2'}`}>{item.body}</p>
                {isLong && (
                  <button
                    onClick={() => toggleNewsExpanded(item.id)}
                    className="mt-1 text-xs font-medium text-primary-600 hover:underline"
                  >
                    {isExpanded ? 'Show Less' : 'View Full'}
                  </button>
                )}
              </div>
              )
            })}
          </div>
        </div>
      )}
    </div>
  )
}
