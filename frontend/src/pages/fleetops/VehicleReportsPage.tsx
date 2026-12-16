import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Download } from 'lucide-react'
import { fleetApi, type DriverRow } from '@/api/fleet'
import { inputClass, secondaryButton, apiErrorMessage } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'
import { darToday, fmtMoney } from '@/api/rent'
import { fleetReportsApi, type ReportData, type ReportKey, type ReportParams } from '@/api/fleetReports'
import type { PermissionKey } from '@/lib/permissions'
import type { PaginatedResponse } from '@/types'
import { VehicleOptions, useAllVehicles } from './shared'

const REPORTS: { key: ReportKey; label: string; needs: PermissionKey[]; dates: boolean; vehicle: boolean; driver: 'no' | 'optional' | 'required' }[] = [
  { key: 'collections', label: 'Rent collections', needs: ['rent.view'], dates: true, vehicle: true, driver: 'optional' },
  { key: 'arrears', label: 'Arrears aging', needs: ['rent.view'], dates: false, vehicle: true, driver: 'optional' },
  { key: 'expenses', label: 'Vehicle expenses', needs: ['fleet.view'], dates: true, vehicle: true, driver: 'no' },
  { key: 'profitability', label: 'Vehicle profitability', needs: ['rent.view', 'fleet.view'], dates: true, vehicle: true, driver: 'no' },
  { key: 'driver-statement', label: 'Driver statement', needs: ['rent.view'], dates: true, vehicle: false, driver: 'required' },
  { key: 'rent-to-own', label: 'Rent-to-own contracts', needs: ['rent.view'], dates: false, vehicle: true, driver: 'optional' },
]

async function allDrivers(): Promise<DriverRow[]> {
  const page = (p: number) => fleetApi.listDrivers({ page: p }).then(r => r.data as PaginatedResponse<DriverRow>)
  const first = await page(1)
  const rest = await Promise.all(Array.from({ length: Math.max(0, first.meta.last_page - 1) }, (_, i) => page(i + 2)))
  return [first, ...rest].flatMap(p => p.data)
}

function cell(type: string, v: string | number | null | undefined): string {
  if (v === null || v === undefined || v === '') return ''
  return type === 'money' ? fmtMoney(Number(v)) : String(v)
}

/** Vehicle V6: reports shown on screen and downloaded as Excel (CSV) or PDF. */
export default function VehicleReportsPage() {
  const { can } = usePermissions()
  const today = darToday()
  const allowed = REPORTS.filter(r => r.needs.every(p => can(p)))
  const [key, setKey] = useState<ReportKey | ''>(allowed[0]?.key ?? '')
  const [from, setFrom] = useState(today.slice(0, 8) + '01')
  const [to, setTo] = useState(today)
  const [vehicleId, setVehicleId] = useState('')
  const [driverId, setDriverId] = useState('')
  const [downloading, setDownloading] = useState<'csv' | 'pdf' | null>(null)

  const def = REPORTS.find(r => r.key === key)
  const { data: vehicles } = useAllVehicles()
  const { data: drivers } = useQuery({ queryKey: ['drivers', 'pick-all'], queryFn: allDrivers, enabled: !!def && def.driver !== 'no', staleTime: 60_000 })

  const params: ReportParams = {
    ...(def?.dates ? { from, to } : {}),
    ...(def?.vehicle && vehicleId ? { vehicle_id: Number(vehicleId) } : {}),
    ...(def && def.driver !== 'no' && driverId ? { driver_id: Number(driverId) } : {}),
  }
  const ready = !!def && (def.driver !== 'required' || driverId !== '') && (!def.dates || (from !== '' && to !== '' && from <= to && to <= today))

  const { data: report, isLoading, error } = useQuery({
    queryKey: ['vehicle-report', key, params],
    queryFn: () => fleetReportsApi.report(key as ReportKey, params).then(r => r.data.data),
    enabled: ready,
  })

  const download = async (format: 'csv' | 'pdf') => {
    if (!def) return
    setDownloading(format)
    try {
      const res = await fleetReportsApi.download(def.key, params, format)
      const url = URL.createObjectURL(new Blob([res.data], { type: format === 'pdf' ? 'application/pdf' : 'text/csv' }))
      const a = document.createElement('a')
      a.href = url
      a.download = `${def.key}-${def.dates ? `${from}-${to}` : today}.${format}`
      document.body.appendChild(a)
      a.click()
      a.remove()
      setTimeout(() => URL.revokeObjectURL(url), 60_000)
    } catch (err) {
      toast.error(apiErrorMessage(err, 'Could not download the report.'))
    } finally {
      setDownloading(null)
    }
  }

  if (allowed.length === 0) return <p className="text-sm text-gray-500">Your role cannot open any vehicle report.</p>

  return (
    <div className="space-y-4">
      <h1 className="text-xl font-semibold text-gray-900">Reports</h1>

      <div className="flex flex-wrap items-end gap-3">
        <select aria-label="Report" value={key} onChange={e => setKey(e.target.value as ReportKey)} className={`${inputClass} w-56`}>
          {allowed.map(r => <option key={r.key} value={r.key}>{r.label}</option>)}
        </select>
        {def?.dates && (
          <>
            <label className="text-sm text-gray-700">From
              <input type="date" aria-label="From" value={from} max={today} onChange={e => setFrom(e.target.value)} className={`${inputClass} ml-2 w-40`} />
            </label>
            <label className="text-sm text-gray-700">To
              <input type="date" aria-label="To" value={to} max={today} onChange={e => setTo(e.target.value)} className={`${inputClass} ml-2 w-40`} />
            </label>
          </>
        )}
        {def?.vehicle && (
          <select aria-label="Vehicle" value={vehicleId} onChange={e => setVehicleId(e.target.value)} className={`${inputClass} w-40`}>
            <option value="">All vehicles</option>
            <VehicleOptions vehicles={vehicles} />
          </select>
        )}
        {def && def.driver !== 'no' && (
          <select aria-label="Driver" value={driverId} onChange={e => setDriverId(e.target.value)} className={`${inputClass} w-48`}>
            <option value="">{def.driver === 'required' ? 'Choose a driver…' : 'All drivers'}</option>
            {(drivers ?? []).map(d => <option key={d.id} value={d.id}>{d.full_name}</option>)}
          </select>
        )}
        <div className="ml-auto flex gap-2">
          <button type="button" disabled={!ready || downloading !== null} onClick={() => void download('csv')} className={`${secondaryButton} inline-flex items-center gap-1`}>
            <Download size={14} /> Excel
          </button>
          <button type="button" disabled={!ready || downloading !== null} onClick={() => void download('pdf')} className={`${secondaryButton} inline-flex items-center gap-1`}>
            <Download size={14} /> PDF
          </button>
        </div>
      </div>

      {def?.driver === 'required' && !driverId && <p className="text-sm text-gray-600">Choose a driver to see their statement.</p>}
      {error && <p role="alert" className="text-sm text-red-600">{apiErrorMessage(error, 'Could not load the report.')}</p>}
      {isLoading && ready && <p className="text-sm text-gray-500">Loading…</p>}

      {report && ready && <ReportTable report={report} />}
    </div>
  )
}

function ReportTable({ report }: { report: ReportData }) {
  const num = (t: string) => t === 'money' || t === 'int'
  return (
    <section aria-label={report.title} className="space-y-2">
      <h2 className="text-base font-semibold text-gray-900">{report.title}</h2>
      <p className="text-sm text-gray-600">{report.subtitle}</p>
      <div className="overflow-x-auto rounded-2xl border border-warm-200 bg-white">
        <table className="min-w-full text-sm">
          <thead className="bg-warm-50 text-left text-xs uppercase text-gray-500">
            <tr>{report.columns.map(c => <th key={c.key} className={`px-3 py-2 ${num(c.type) ? 'text-right' : ''}`}>{c.label}</th>)}</tr>
          </thead>
          <tbody>
            {report.rows.length === 0 && (
              <tr><td colSpan={report.columns.length} className="px-3 py-6 text-center text-gray-500">Nothing to show for this period.</td></tr>
            )}
            {report.rows.map((row, i) => (
              <tr key={i} className="border-t border-warm-100">
                {report.columns.map(c => <td key={c.key} className={`px-3 py-2 ${num(c.type) ? 'text-right' : ''}`}>{cell(c.type, row[c.key])}</td>)}
              </tr>
            ))}
            {report.rows.length > 0 && Object.keys(report.totals).length > 0 && (
              <tr className="border-t-2 border-primary-200 font-semibold">
                {report.columns.map((c, i) => (
                  <td key={c.key} className={`px-3 py-2 ${num(c.type) ? 'text-right' : ''}`}>{i === 0 ? 'Total' : cell(c.type, report.totals[c.key])}</td>
                ))}
              </tr>
            )}
          </tbody>
        </table>
      </div>
    </section>
  )
}
