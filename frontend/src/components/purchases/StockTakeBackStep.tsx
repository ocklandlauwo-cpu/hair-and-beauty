import type { Availability } from '@/api/purchases'
import { insufficientMessage, takeBackStatus, type TakeBackValue } from './corrections'
import { parseQty } from '@/lib/quantity'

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
}: {
  availability: Availability
  value: TakeBackValue
  onChange: (value: TakeBackValue) => void
  title?: string
}) {
  const status = takeBackStatus(a, value)

  if (status.insufficient) {
    return (
      <section className="space-y-2">
        {title && <h3 className="text-sm font-semibold text-gray-900">{title}</h3>}
        <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">
          {insufficientMessage(parseQty(a.removable), parseQty(a.required))}
        </p>
      </section>
    )
  }

  const set = (locationId: number, stock: number, raw: string) => {
    const n = Math.floor(Number(raw))
    const q = Number.isFinite(n) ? Math.max(0, Math.min(stock, n)) : 0
    onChange({ ...value, [locationId]: q })
  }

  const totalOk = status.allocated === status.remainder

  return (
    <section className="space-y-2">
      {title && <h3 className="text-sm font-semibold text-gray-900">{title}</h3>}
      <p className="text-xs text-gray-500">
        {a.required} to remove. The store doesn't hold enough, so choose which shops give back the rest.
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
            <td className="py-2 text-right text-gray-600">{a.store.stock}</td>
            <td className="py-2 text-right text-gray-600">takes {status.fromStore} (automatic)</td>
          </tr>
          {a.shops.map((s) => (
            <tr key={s.location_id}>
              <td className="py-2 text-gray-800">{s.name}</td>
              <td className="py-2 text-right text-gray-600">{s.stock}</td>
              <td className="py-2 text-right">
                <input
                  type="number"
                  min={0}
                  max={s.stock}
                  step={1}
                  aria-label={`Take from ${s.name}`}
                  value={value[s.location_id] ? value[s.location_id] : ''}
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
        Shops total: {status.allocated} of {status.remainder}
      </p>
    </section>
  )
}
