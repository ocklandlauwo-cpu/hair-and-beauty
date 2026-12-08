import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { ChevronDown, ChevronRight } from 'lucide-react'
import {
  purchasesApi, type AdjustmentAction, type LineSnapshot, type PurchaseAdjustment, type PurchaseItem, type RemovalPlan,
} from '@/api/purchases'
import { locationsApi } from '@/api/locations'
import { fmtNumber } from './corrections'
import { formatQty, toMilli, type Measure, type Qty } from '@/lib/quantity'

const ACTION_LABEL: Record<AdjustmentAction, string> = {
  edit_line: 'Edited line',
  add_line: 'Added line',
  delete_line: 'Deleted line',
  delete_purchase: 'Deleted purchase',
}

function isPlan(a: unknown): a is RemovalPlan {
  return !!a && typeof a === 'object' && 'store' in a && 'shops' in a
}

function fmtWhen(iso: string): string {
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return iso
  return d.toLocaleString('en-GB', { timeZone: 'Africa/Dar_es_Salaam', dateStyle: 'medium', timeStyle: 'short' })
}

/** The expandable correction history of one purchase (admin only), oldest first. */
export default function PurchaseCorrectionsHistory({ purchaseId, items }: { purchaseId: number; items: PurchaseItem[] }) {
  const [open, setOpen] = useState(false)

  const { data, isLoading, isError } = useQuery({
    queryKey: ['purchase-adjustments', purchaseId],
    queryFn: () => purchasesApi.adjustments(purchaseId).then((r) => r.data),
    enabled: open,
  })
  const { data: locations } = useQuery({
    queryKey: ['locations'],
    queryFn: () => locationsApi.list().then((r) => r.data.data),
    enabled: open,
  })

  // Names come from the server (covering deleted lines), falling back to the purchase's current lines.
  const productName = (productId?: number | null) => {
    if (productId == null) return 'Line'
    return data?.products?.[String(productId)]
      ?? items.find((i) => i.product_id === productId)?.product_name
      ?? `Product #${productId}`
  }
  const measureOf = (productId?: number | null): Measure | undefined => {
    if (productId == null) return undefined
    return data?.measures?.[String(productId)] ?? items.find((i) => i.product_id === productId)?.measure
  }
  const qty = (q: Qty | undefined | null, productId?: number | null) => formatQty(q ?? 0, measureOf(productId))
  const itemProduct = (a: PurchaseAdjustment) => a.product_id ?? items.find((x) => x.id === a.purchase_item_id)?.product_id
  const itemName = (a: PurchaseAdjustment) => productName(itemProduct(a))
  const locationName = (id: number) => locations?.find((l) => l.id === id)?.name ?? `Location #${id}`
  const shopsText = (plan: RemovalPlan, productId?: number | null) =>
    plan.shops.map((s) => `${locationName(s.location_id)} ${qty(s.quantity, productId)}`).join(', ')

  const change = (a: PurchaseAdjustment): string => {
    const line = (s: LineSnapshot | null, productId?: number | null) => (s ? `${qty(s.quantity, productId)} × ${fmtNumber(s.unit_cost ?? 0)}` : '')
    switch (a.action) {
      case 'edit_line': {
        const parts: string[] = []
        if (toMilli(a.old?.quantity) !== toMilli(a.new?.quantity)) {
          parts.push(`qty ${qty(a.old?.quantity, itemProduct(a))} → ${qty(a.new?.quantity, itemProduct(a))}`)
        }
        if (Number(a.old?.unit_cost) !== Number(a.new?.unit_cost)) {
          parts.push(`cost ${fmtNumber(a.old?.unit_cost ?? 0)} → ${fmtNumber(a.new?.unit_cost ?? 0)}`)
        }
        return `${itemName(a)}: ${parts.join(', ') || 'no change'}`
      }
      case 'add_line':
        return `${productName(a.new?.product_id ?? a.product_id)}: ${line(a.new, a.new?.product_id ?? a.product_id)}`
      case 'delete_line':
        return `${productName(a.old?.product_id ?? a.product_id)}: ${line(a.old, a.old?.product_id ?? a.product_id)}`
      case 'delete_purchase': {
        const n = a.old?.items?.length ?? 0
        return `${n} line${n === 1 ? '' : 's'} removed`
      }
    }
  }

  const shops = (a: PurchaseAdjustment): string => {
    if (!a.allocations) return '—'
    if (isPlan(a.allocations)) return shopsText(a.allocations, itemProduct(a)) || '—'
    const parts = Object.entries(a.allocations)
      .filter(([, plan]) => plan.shops.length > 0)
      .map(([productId, plan]) => `${productName(Number(productId))}: ${shopsText(plan, Number(productId))}`)
    return parts.join('; ') || '—'
  }

  return (
    <div className="border-t border-gray-100 px-4 py-2">
      <button
        type="button"
        aria-expanded={open}
        onClick={() => setOpen((o) => !o)}
        className="flex items-center gap-1 text-xs font-medium text-gray-600 hover:text-gray-900"
      >
        {open ? <ChevronDown size={12} /> : <ChevronRight size={12} />}
        Corrections
      </button>
      {open && (
        isLoading ? <p className="py-2 text-xs text-gray-400">Loading…</p>
        : isError ? <p className="py-2 text-xs text-red-600">Could not load the corrections.</p>
        : !data?.data.length ? <p className="py-2 text-xs text-gray-400">No corrections.</p>
        : (
          <div className="mt-2 overflow-x-auto">
            <table className="w-full text-xs">
              <thead>
                <tr className="text-gray-500">
                  <th className="py-1 pr-3 text-left font-medium">When</th>
                  <th className="py-1 pr-3 text-left font-medium">Who</th>
                  <th className="py-1 pr-3 text-left font-medium">Action</th>
                  <th className="py-1 pr-3 text-left font-medium">Change</th>
                  <th className="py-1 pr-3 text-left font-medium">Reason</th>
                  <th className="py-1 text-left font-medium">Shops</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100">
                {data.data.map((a) => (
                  <tr key={a.id} className="align-top">
                    <td className="py-1.5 pr-3 whitespace-nowrap text-gray-600">{fmtWhen(a.created_at)}</td>
                    <td className="py-1.5 pr-3 text-gray-800">{a.performed_by_name ?? `User #${a.performed_by}`}</td>
                    <td className="py-1.5 pr-3 whitespace-nowrap text-gray-800">{ACTION_LABEL[a.action] ?? a.action}</td>
                    <td className="py-1.5 pr-3 text-gray-700">{change(a)}</td>
                    <td className="py-1.5 pr-3 text-gray-600">{a.reason}</td>
                    <td className="py-1.5 text-gray-600">{shops(a)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )
      )}
    </div>
  )
}
