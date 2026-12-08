import { useState } from 'react'
import type { Availability } from '@/api/purchases'
import { insufficientMessage, takeBackStatus, type TakeBackValue } from './corrections'
import { formatQty, parseQty, qtyInputProps, toMilli, type Measure } from '@/lib/quantity'

/**
 * Where removed stock comes from: the store first (automatic, up to its stock), then the shops the
 * admin chooses. The shop amounts must add up exactly to the remainder; the parent disables its
 * Confirm button until takeBackStatus(...).valid.
 */
export default function StockTakeBackStep({
  availability: a,
  value,
  onChange,
  title,
  measure,
}: {
  availability: Availability
  value: TakeBackValue
  onChange: (value: TakeBackValue) => void
  title?: string
  /** The product's measure: pieces take whole numbers, measured products up to 3 decimals. */
  measure?: Measure
}) {
  const status = takeBackStatus(a, value)
  // What was typed per shop, so a half-typed "1." survives until it becomes 1.5.
  const [typed, setTyped] = useState<Record<number, string>>({})

  if (status.insufficient) {
    return (
      <section className="space-y-2">
        {title && <h3 className="text-sm font-semibold text-gray-900">{title}</h3>}
        <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
          {insufficientMessage(a.removable, a.required, measure)}
        </p>
      </section>
    )
  }

  const shown = (locationId: number) => {
    const t = typed[locationId]
    const v = value[locationId] ?? 0
    if (t !== undefined && toMilli(t) === toMilli(v)) return t
    return v ? String(v) : ''
  }

  const set = (locationId: number, stock: number, raw: string) => {
    setTyped((prev) => ({ ...prev, [locationId]: raw }))
    const entered = Number(raw)
    // Whole pieces; a measured product keeps up to 3 decimals.
    const n = !measure || measure === 'piece' ? Math.floor(entered) : Math.floor(entered * 1000 + 1e-6) / 1000
    const q = Number.isFinite(n) ? Math.max(0, Math.min(stock, n)) : 0
    onChange({ ...value, [locationId]: q })
  }

  const totalOk = toMilli(status.allocated) === toMilli(status.remainder)

  return (
    <section className="space-y-2">
      {title && <h3 className="text-sm font-semibold text-gray-900">{title}</h3>}
      <p className="text-xs text-gray-500">
        {formatQty(a.required, measure)} to remove. The store doesn't hold enough, so choose which shops give back the rest.
      </p>
      <table className="w-full text-sm">
        <thead>
          <tr className="text-xs text-gray-500">
            <th className="py-1 text-left font-medium">Location</th>
            <th className="py-1 text-right font-medium">In stock</th>
            <th className="py-1 text-right font-medium">Take</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-gray-100">
          <tr>
            <td className="py-2 text-gray-800">{a.store.name}</td>
            <td className="py-2 text-right text-gray-600">{formatQty(a.store.stock, measure)}</td>
            <td className="py-2 text-right text-gray-600">takes {formatQty(status.fromStore, measure)} (automatic)</td>
          </tr>
          {a.shops.map((s) => (
            <tr key={s.location_id}>
              <td className="py-2 text-gray-800">{s.name}</td>
              <td className="py-2 text-right text-gray-600">{formatQty(s.stock, measure)}</td>
              <td className="py-2 text-right">
                <input
                  type="number"
                  {...qtyInputProps(measure ?? 'piece')}
                  min={0}
                  max={parseQty(s.stock)}
                  aria-label={`Take from ${s.name}`}
                  value={shown(s.location_id)}
                  placeholder="0"
                  onChange={(e) => set(s.location_id, parseQty(s.stock), e.target.value)}
                  className="h-9 w-20 rounded-lg border border-warm-200 px-2 text-right text-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20"
                />
              </td>
            </tr>
          ))}
        </tbody>
      </table>
      <p role="status" className={`text-sm font-medium ${totalOk ? 'text-green-700' : 'text-amber-700'}`}>
        Shops total: {formatQty(status.allocated, measure)} of {formatQty(status.remainder, measure)}
      </p>
    </section>
  )
}
