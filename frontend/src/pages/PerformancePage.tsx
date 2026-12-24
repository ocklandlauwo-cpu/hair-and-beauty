import { useMemo, useState } from 'react'
import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { Download, Lock, UserCheck } from 'lucide-react'
import { performanceApi, type PerformanceReport, type PerformanceRow } from '@/api/performance'
import { locationsApi } from '@/api/locations'
import { useEntitlements } from '@/hooks/useEntitlements'

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const tzs = (v: string | number) => Number(v).toLocaleString('en-US', { maximumFractionDigits: 0 })
const field = 'h-9 rounded-md border border-gray-300 bg-white px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'

type Key = Exclude<keyof PerformanceRow, 'user_id' | 'role' | 'is_active'>
const COLUMNS: Array<{ key: Key; label: string; money?: boolean }> = [
  { key: 'name', label: 'Employee' },
  { key: 'sales_count', label: 'Sales' },
  { key: 'sales_value', label: 'Sales (TZS)', money: true },
  { key: 'service_lines', label: 'Service jobs' },
  { key: 'service_units', label: 'Service units' },
  { key: 'orders_completed', label: 'Orders completed' },
  { key: 'orders_value', label: 'Orders (TZS)', money: true },
  { key: 'assigned_done', label: 'Assigned done' },
  { key: 'assigned_late', label: 'Assigned late' },
  { key: 'wastage_entries', label: 'Wastage' },
  { key: 'wastage_cost', label: 'Wastage (TZS)', money: true },
  { key: 'readings', label: 'Readings' },
  { key: 'unaccounted_pages', label: 'Unaccounted pages' },
  { key: 'days_present', label: 'Days present' },
  { key: 'hours', label: 'Hours' },
]

/** Stationery: each employee's figures for a period and shop (owner only). No scores or ranks. */
export default function PerformancePage() {
  const today = new Date()
  const [from, setFrom] = useState(iso(new Date(today.getFullYear(), today.getMonth(), 1)))
  const [to, setTo] = useState(iso(today))
  const [shop, setShop] = useState<number | ''>('')
  const [sort, setSort] = useState<{ key: Key; desc: boolean }>({ key: 'name', desc: false })
  const exportLock = useEntitlements().lockFor('excel_pdf_reports')

  const { data: locations } = useQuery({ queryKey: ['locations'], queryFn: () => locationsApi.list().then(r => r.data.data) })
  const shops = (locations ?? []).filter(l => l.type === 'shop' && l.is_active)
  const rangeOk = !!from && !!to && from <= to
  const { data } = useQuery({
    queryKey: ['reports', 'performance', from, to, shop],
    queryFn: () => performanceApi.get({ from, to, ...(shop === '' ? {} : { location_id: shop }) }).then(r => r.data.data),
    enabled: rangeOk,
    placeholderData: keepPreviousData,
  })

  // Attendance columns only when the server includes them (permission and module).
  const columns = data?.attendance === false ? COLUMNS.filter(c => c.key !== 'days_present' && c.key !== 'hours') : COLUMNS
  const rows = useMemo(() => {
    const out = [...(data?.rows ?? [])]
    out.sort((a, b) => {
      const x = a[sort.key], y = b[sort.key]
      const cmp = sort.key === 'name' ? String(x).localeCompare(String(y)) : Number(x) - Number(y)
      return sort.desc ? -cmp : cmp
    })
    return out
  }, [data, sort])

  const cell = (r: PerformanceRow | PerformanceReport['totals'], c: (typeof COLUMNS)[number]) => {
    const v = (r as Record<string, unknown>)[c.key]
    return c.money ? tzs(String(v)) : String(v ?? '')
  }

  const download = async () => {
    if (!data) return
    const { Workbook } = await import('exceljs')
    const wb = new Workbook()
    const ws = wb.addWorksheet('Performance')
    ws.addRow([`Employee performance ${data.period.from} to ${data.period.to}`])
    ws.addRow(columns.map(c => c.label))
    rows.forEach(r => ws.addRow(columns.map(c => (c.key === 'name' ? r.name : Number(r[c.key])))))
    ws.addRow(columns.map(c => (c.key === 'name' ? 'Total' : Number((data.totals as Record<string, unknown>)[c.key]))))
    ws.getRow(2).font = { bold: true }
    const blob = new Blob([await wb.xlsx.writeBuffer()], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url; a.download = `performance-${data.period.from}-${data.period.to}.xlsx`; a.click()
    URL.revokeObjectURL(url)
  }

  return (
    <div className="space-y-4">
      <div>
        <h1 className="flex items-center gap-2 text-xl font-bold text-gray-900"><UserCheck size={20} /> Employee Performance</h1>
        <p className="mt-1 text-sm text-gray-500">Each person's figures for the period. They are for your judgement: nothing is scored or ranked, and a counter gap is not proof of anything.</p>
      </div>
      <div className="flex flex-wrap items-end gap-3 rounded-xl border border-warm-200 bg-white p-4">
        <div>
          <label htmlFor="pf-from" className="mb-1 block text-xs font-medium text-gray-500">From</label>
          <input id="pf-from" type="date" value={from} max={to} onChange={e => setFrom(e.target.value)} className={field} />
        </div>
        <div>
          <label htmlFor="pf-to" className="mb-1 block text-xs font-medium text-gray-500">To</label>
          <input id="pf-to" type="date" value={to} min={from} onChange={e => setTo(e.target.value)} className={field} />
        </div>
        {shops.length > 1 && (
          <div>
            <label htmlFor="pf-shop" className="mb-1 block text-xs font-medium text-gray-500">Shop</label>
            <select id="pf-shop" value={shop} onChange={e => setShop(e.target.value === '' ? '' : Number(e.target.value))} className={field}>
              <option value="">All shops</option>
              {shops.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
          </div>
        )}
        <button type="button" onClick={() => void download()} disabled={!data || !!exportLock} title={exportLock ?? undefined}
          className="ml-auto flex h-9 items-center gap-2 rounded-md border border-gray-300 px-3 text-sm hover:bg-gray-50 disabled:opacity-50">
          {exportLock ? <Lock size={14} aria-hidden="true" /> : <Download size={14} />} Download Excel
        </button>
      </div>

      <div className="overflow-x-auto rounded-xl border border-warm-200 bg-white">
        <table className="w-full min-w-[1100px] text-sm">
          <thead className="bg-gray-50 text-xs text-gray-500">
            <tr>
              {columns.map(c => (
                <th key={c.key} className={`px-3 py-2 font-medium ${c.key === 'name' ? 'text-left' : 'text-right'}`}
                  aria-sort={sort.key === c.key ? (sort.desc ? 'descending' : 'ascending') : 'none'}>
                  <button type="button" onClick={() => setSort(s => ({ key: c.key, desc: s.key === c.key ? !s.desc : c.key !== 'name' }))} className="hover:text-gray-800">
                    {c.label}{sort.key === c.key ? (sort.desc ? ' ↓' : ' ↑') : ''}
                  </button>
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100">
            {rows.length === 0 && <tr><td colSpan={columns.length} className="px-3 py-6 text-center text-gray-400">No employees.</td></tr>}
            {rows.map(r => (
              <tr key={r.user_id}>
                {columns.map(c => (
                  <td key={c.key} className={`px-3 py-2 tabular-nums ${c.key === 'name' ? 'text-left' : 'text-right'} ${c.key === 'unaccounted_pages' && r.unaccounted_pages > 0 ? 'text-red-600' : ''}`}>
                    {c.key === 'name' ? <>{r.name}{!r.is_active && <span className="ml-1 text-xs text-gray-400">(inactive)</span>}</> : cell(r, c)}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
          {data && (
            <tfoot className="bg-gray-50 font-medium">
              <tr>
                {columns.map(c => (
                  <td key={c.key} className={`px-3 py-2 tabular-nums ${c.key === 'name' ? 'text-left' : 'text-right'}`}>{c.key === 'name' ? 'Total' : cell(data.totals, c)}</td>
                ))}
              </tr>
            </tfoot>
          )}
        </table>
      </div>
    </div>
  )
}
