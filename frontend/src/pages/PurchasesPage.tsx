import { Fragment, useState } from 'react'
import { Link } from 'react-router-dom'
import { useQuery } from '@tanstack/react-query'
import { ChevronDown, ChevronRight, Plus, History, TrendingUp, Pencil, Trash2, Lock } from 'lucide-react'
import { purchasesApi, type Purchase, type PurchaseDetail, type PurchaseItem, type ForecastRow } from '@/api/purchases'
import { locationsApi } from '@/api/locations'
import { useAuth } from '@/contexts/AuthContext'
import { usePermissions } from '@/hooks/usePermissions'
import { useEntitlements } from '@/hooks/useEntitlements'
import UpgradePage from '@/pages/UpgradePage'
import { isWithinCorrectionWindow } from '@/components/purchases/corrections'
import EditPurchaseLineDialog from '@/components/purchases/EditPurchaseLineDialog'
import AddPurchaseLineDialog from '@/components/purchases/AddPurchaseLineDialog'
import DeletePurchaseLineDialog from '@/components/purchases/DeletePurchaseLineDialog'
import DeletePurchaseDialog from '@/components/purchases/DeletePurchaseDialog'
import PurchaseCorrectionsHistory from '@/components/purchases/PurchaseCorrectionsHistory'
import { formatQty } from '@/lib/quantity'

function fmt(n: number | string) {
  return Number(n).toLocaleString('en-US')
}

/**
 * A purchase's lines. Admins can correct a purchase dated within the last 30 days (EAT; the server
 * enforces it too); a deleted purchase is read-only. Admins also see its corrections history.
 */
function PurchaseItems({ id, canCorrect, showHistory }: { id: number; canCorrect: boolean; showHistory: boolean }) {
  const [editing, setEditing] = useState<PurchaseItem | null>(null)
  const [deleting, setDeleting] = useState<PurchaseItem | null>(null)
  const [adding, setAdding] = useState(false)
  const [deletingPurchase, setDeletingPurchase] = useState(false)

  const { data, isLoading } = useQuery({
    queryKey: ['purchase', id],
    queryFn: () => purchasesApi.show(id).then(r => r.data.data as PurchaseDetail),
  })

  if (isLoading) return <p className="px-4 py-3 text-sm text-gray-400">Loading…</p>
  if (!data) return <p className="px-4 py-3 text-sm text-gray-400">No items.</p>
  const items = data.items ?? []

  return (
    <div>
      {items.length === 0 ? (
        <p className="px-4 py-3 text-sm text-gray-400">No items.</p>
      ) : (
        <table className="w-full text-sm">
          <thead>
            <tr className="text-xs text-gray-500 bg-gray-50">
              <th className="px-4 py-2 text-left font-medium">Product</th>
              <th className="px-4 py-2 text-right font-medium">Qty</th>
              <th className="px-4 py-2 text-right font-medium">Unit Cost (TZS)</th>
              <th className="px-4 py-2 text-right font-medium">Line Total (TZS)</th>
              {canCorrect && <th className="w-20 px-4 py-2"><span className="sr-only">Actions</span></th>}
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {items.map(item => (
              <tr key={item.id}>
                <td className="px-4 py-2 text-gray-800">{item.product_name}</td>
                <td className="px-4 py-2 text-right text-gray-600">{formatQty(item.quantity, item.measure)}</td>
                <td className="px-4 py-2 text-right text-gray-600">{fmt(Number(item.unit_cost))}</td>
                <td className="px-4 py-2 text-right font-medium">{fmt(item.line_total)}</td>
                {canCorrect && (
                  <td className="px-4 py-2 text-right whitespace-nowrap">
                    <button
                      type="button"
                      aria-label={`Edit ${item.product_name}`}
                      title="Edit line"
                      onClick={() => setEditing(item)}
                      className="rounded p-1 text-gray-400 hover:bg-gray-100 hover:text-primary-600"
                    >
                      <Pencil size={14} />
                    </button>
                    <button
                      type="button"
                      aria-label={`Delete ${item.product_name}`}
                      title="Delete line"
                      onClick={() => setDeleting(item)}
                      className="rounded p-1 text-gray-400 hover:bg-gray-100 hover:text-red-600"
                    >
                      <Trash2 size={14} />
                    </button>
                  </td>
                )}
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {canCorrect && (
        <div className="flex flex-wrap justify-end gap-2 border-t border-gray-100 px-4 py-2">
          <button
            type="button"
            onClick={() => setAdding(true)}
            className="flex items-center gap-1 rounded-md border border-gray-300 bg-white px-3 h-8 text-xs font-medium text-gray-700 hover:bg-gray-50"
          >
            <Plus size={12} /> Add line
          </button>
          <button
            type="button"
            onClick={() => setDeletingPurchase(true)}
            className="flex items-center gap-1 rounded-md border border-red-200 bg-white px-3 h-8 text-xs font-medium text-red-600 hover:bg-red-50"
          >
            <Trash2 size={12} /> Delete purchase
          </button>
        </div>
      )}

      {showHistory && <PurchaseCorrectionsHistory purchaseId={id} items={items} />}

      {editing && <EditPurchaseLineDialog purchaseId={id} item={editing} onClose={() => setEditing(null)} />}
      {deleting && (
        <DeletePurchaseLineDialog
          purchaseId={id}
          item={deleting}
          isLastLine={items.length === 1}
          onClose={() => setDeleting(null)}
          onDeletePurchase={() => { setDeleting(null); setDeletingPurchase(true) }}
        />
      )}
      {adding && <AddPurchaseLineDialog purchaseId={id} onClose={() => setAdding(false)} />}
      {deletingPurchase && <DeletePurchaseDialog purchase={data} onClose={() => setDeletingPurchase(false)} />}
    </div>
  )
}

// ── Forecast Tab ─────────────────────────────────────────────────────────
function ForecastTab() {
  const [locationId, setLocationId] = useState('')
  const [months, setMonths] = useState('3')

  const { data: locations } = useQuery({
    queryKey: ['locations'],
    queryFn: () => locationsApi.list().then(r => r.data.data),
  })

  const { data, isLoading, isFetching } = useQuery({
    queryKey: ['purchase-forecast', locationId, months],
    queryFn: () => purchasesApi.forecast(Number(locationId), Number(months)).then(r => r.data.data),
    enabled: !!locationId,
  })

  const shops = (locations ?? []).filter(l => l.type === 'shop' && l.is_active)
  // Stationery: the forecast counts service materials and wastage too.
  const usesUp = (data ?? []).some(r => r.avg_daily_use !== undefined)

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-3">
        <select
          value={locationId}
          onChange={e => setLocationId(e.target.value)}
          className="h-9 rounded-md border border-gray-300 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
        >
          <option value="">Select shop…</option>
          {shops.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
        </select>

        <select
          value={months}
          onChange={e => setMonths(e.target.value)}
          className="h-9 rounded-md border border-gray-300 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
        >
          {Array.from({ length: 11 }, (_, i) => i + 2).map(m => (
            <option key={m} value={m}>{m} month{m !== 1 ? 's' : ''}</option>
          ))}
        </select>
      </div>

      {!locationId && (
        <div className="rounded-2xl border border-gray-200 bg-white p-8 text-center">
          <p className="text-sm text-gray-400">Select a shop to see its purchase forecast.</p>
        </div>
      )}

      {locationId && (isLoading || isFetching) && (
        <p className="text-sm text-gray-400">Loading…</p>
      )}

      {locationId && !isLoading && !isFetching && data && data.length === 0 && (
        <div className="rounded-2xl border border-gray-200 bg-white p-8 text-center">
          <p className="text-sm text-gray-400">No active products found.</p>
        </div>
      )}

      {locationId && !isLoading && !isFetching && data && data.length > 0 && (
        <div className="overflow-x-auto rounded-lg border border-gray-200">
          <table className="min-w-full text-sm">
            <thead className="bg-gray-50 text-xs text-gray-500">
              <tr>
                <th className="px-4 py-3 text-left font-medium">Product</th>
                <th className="px-4 py-3 text-left font-medium">Category</th>
                <th className="px-4 py-3 text-right font-medium">Buying Price (TZS)</th>
                <th className="px-4 py-3 text-right font-medium">{usesUp ? 'Used per Day' : 'Avg Daily Sales'}</th>
                <th className="px-4 py-3 text-right font-medium">Current Stock</th>
                {usesUp && <th className="px-4 py-3 text-right font-medium">Days Left</th>}
                <th className="px-4 py-3 text-right font-medium">Projected Need</th>
                <th className="px-4 py-3 text-right font-medium">Suggested Purchase Qty</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-100">
              {data.map((row: ForecastRow) => (
                <tr key={row.product_id}>
                  <td className="px-4 py-3 text-gray-800">{row.product_name}</td>
                  <td className="px-4 py-3 text-gray-500 text-xs">{row.category_name ?? '—'}</td>
                  <td className="px-4 py-3 text-right text-gray-600">{fmt(Number(row.latest_cost))}</td>
                  <td className="px-4 py-3 text-right text-gray-600">
                    {usesUp ? Number(row.avg_daily_use).toFixed(2) : Number(row.avg_daily_sales).toFixed(2)}
                    {usesUp && (Number(row.daily_services) > 0 || Number(row.daily_wastage) > 0) && (
                      <span className="block text-xs text-gray-400">
                        sold {Number(row.avg_daily_sales).toFixed(2)} · services {Number(row.daily_services).toFixed(2)} · wasted {Number(row.daily_wastage).toFixed(2)}
                      </span>
                    )}
                  </td>
                  <td className="px-4 py-3 text-right text-gray-600">{formatQty(row.current_stock, row.measure)}</td>
                  {usesUp && <td className={`px-4 py-3 text-right ${row.days_left != null && row.days_left < 7 ? 'font-medium text-red-600' : 'text-gray-600'}`}>{row.days_left ?? '—'}</td>}
                  <td className="px-4 py-3 text-right text-gray-600">{formatQty(row.projected_need, row.measure)}</td>
                  <td className="px-4 py-3 text-right font-semibold text-gray-900">
                    {row.packs_to_buy
                      ? <>{row.packs_to_buy} {row.pack_name}{row.packs_to_buy > 1 ? 's' : ''} <span className="font-normal text-gray-500">({formatQty(row.suggested_purchase_qty, row.measure)})</span></>
                      : formatQty(row.suggested_purchase_qty, row.measure)}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}

export default function PurchasesPage() {
  const { user } = useAuth()
  const [tab, setTab] = useState<'history' | 'forecast'>('history')
  const [expandedId, setExpandedId] = useState<number | null>(null)
  const [showDeleted, setShowDeleted] = useState(false)
  const { can } = usePermissions()
  const isAdmin = can('purchases.correct')
  const includeDeleted = isAdmin && showDeleted
  const access = useEntitlements()
  const forecastLock = access.lockFor('purchase_forecast')
  // Into the store (distribution) or a shop (direct_purchase_roles), as in NewPurchasePage.
  const canRecord = !!user && can('purchases.record')
    && (access.hasModule('distribution') || (access.directPurchaseRoles as readonly string[]).includes(user.role))

  const { data, isLoading } = useQuery({
    queryKey: ['purchases', { includeDeleted }],
    queryFn: () => purchasesApi.list(1, includeDeleted).then(r => r.data),
  })

  const purchases: Purchase[] = data?.data ?? []

  const toggle = (id: number) => setExpandedId(prev => prev === id ? null : id)

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <h1 className="text-xl font-semibold text-gray-900">Purchases</h1>
        {tab === 'history' && canRecord && (
          <Link
            to="/purchases/new"
            className="flex items-center gap-2 rounded-md bg-primary-600 px-4 h-10 text-sm font-medium text-white hover:bg-primary-700"
          >
            <Plus size={16} /> Record Purchase
          </Link>
        )}
      </div>

      <div className="flex gap-1 border-b border-gray-200 overflow-x-auto">
        {([
          ['history',  'History',  History],
          ['forecast', 'Forecast', TrendingUp],
        ] as const).map(([id, label, Icon]) => (
          <button
            key={id}
            onClick={() => setTab(id)}
            title={id === 'forecast' && forecastLock ? forecastLock : undefined}
            className={`flex shrink-0 items-center gap-2 px-3 sm:px-4 py-2.5 text-sm font-medium border-b-2 -mb-px whitespace-nowrap ${tab === id ? 'border-primary-600 text-primary-600' : 'border-transparent text-gray-500 hover:text-gray-700'}`}
          >
            <Icon size={14} />
            {label}
            {id === 'forecast' && forecastLock && <Lock size={12} aria-hidden="true" className="text-gray-400" />}
          </button>
        ))}
      </div>

      {tab === 'history' && isAdmin && (
        <label className="flex w-fit items-center gap-2 text-sm text-gray-600">
          <input
            type="checkbox"
            checked={showDeleted}
            onChange={e => setShowDeleted(e.target.checked)}
            className="h-4 w-4 rounded border-gray-300"
          />
          Show deleted
        </label>
      )}

      {tab === 'history' && (
        isLoading ? (
          <p className="text-sm text-gray-400 py-8 text-center">Loading…</p>
        ) : purchases.length === 0 ? (
          <p className="text-sm text-gray-400 py-8 text-center">No purchases recorded.</p>
        ) : (
          <div className="overflow-x-auto rounded-lg border border-gray-200">
            <table className="min-w-full text-sm">
              <thead className="bg-gray-50 text-xs text-gray-500">
                <tr>
                  <th className="w-8" />
                  <th className="px-4 py-3 text-left font-medium">#</th>
                  <th className="px-4 py-3 text-left font-medium">Date</th>
                  <th className="px-4 py-3 text-left font-medium">Supplier</th>
                  <th className="px-4 py-3 text-right font-medium">Total Amount (TZS)</th>
                </tr>
              </thead>
              <tbody>
                {purchases.map(p => {
                  const isDeleted = !!p.deleted_at
                  const canCorrect = isAdmin && !isDeleted && isWithinCorrectionWindow(p.purchase_date)
                  return (
                    <Fragment key={p.id}>
                      <tr
                        onClick={() => toggle(p.id)}
                        className={`border-t border-gray-100 cursor-pointer ${isDeleted ? 'bg-gray-50 text-gray-400 opacity-70' : 'hover:bg-gray-50'}`}
                      >
                        <td className="pl-3 text-gray-400">
                          {expandedId === p.id
                            ? <ChevronDown size={14} />
                            : <ChevronRight size={14} />}
                        </td>
                        <td className="px-4 py-3 text-gray-500">
                          #{p.id}
                          {isDeleted && (
                            <span className="ml-2 rounded bg-gray-200 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-gray-600">Deleted</span>
                          )}
                        </td>
                        <td className={`px-4 py-3 ${isDeleted ? '' : 'text-gray-800'}`}>
                          {new Date(p.purchase_date).toLocaleDateString()}
                        </td>
                        <td className={`px-4 py-3 ${isDeleted ? '' : 'text-gray-600'}`}>
                          {p.supplier_name ?? '—'}
                          {isDeleted && p.delete_reason && (
                            <p className="text-xs italic text-gray-500">Reason: {p.delete_reason}</p>
                          )}
                        </td>
                        <td className={`px-4 py-3 text-right font-medium ${isDeleted ? 'line-through' : 'text-gray-900'}`}>
                          {fmt(p.total_amount)}
                        </td>
                      </tr>

                      {expandedId === p.id && (
                        <tr className="bg-gray-50/60">
                          <td colSpan={5} className="border-t border-gray-100">
                            <PurchaseItems id={p.id} canCorrect={canCorrect} showHistory={isAdmin} />
                          </td>
                        </tr>
                      )}
                    </Fragment>
                  )
                })}
              </tbody>
            </table>
          </div>
        )
      )}

      {tab === 'forecast' && (forecastLock ? <UpgradePage message={forecastLock} /> : <ForecastTab />)}
    </div>
  )
}
