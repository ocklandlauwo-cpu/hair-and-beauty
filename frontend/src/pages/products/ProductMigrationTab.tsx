import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Download, Plus, Trash2, Upload } from 'lucide-react'
import { productMigrationApi, MIGRATION_COLUMNS, type MigrationResult, type MigrationRowInput } from '@/api/productMigration'
import { locationsApi } from '@/api/locations'
import { readSheet, sampleSheet } from '@/lib/migrationSheet'
import Badge from '@/components/ui/Badge'
import { apiErrorMessage } from '@/lib/utils'

const cell = 'h-8 w-full rounded border border-gray-300 px-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'
const blankRow = (): MigrationRowInput => ({ name: '', category: '', quantity: '', purchase_price: '', wholesale_price: '', retail_price: '', wholesale_threshold: '' })

/**
 * Product migration: bring existing products in with their current stock, from an Excel sheet
 * (sample provided) or typed. A preview shows what will happen before anything is saved.
 */
export default function ProductMigrationTab() {
  const qc = useQueryClient()
  const [mode, setMode] = useState<'excel' | 'manual'>('excel')
  const [locationId, setLocationId] = useState<number | ''>('')
  const [rows, setRows] = useState<MigrationRowInput[]>([])
  const [manual, setManual] = useState<MigrationRowInput[]>([blankRow()])
  const [fileName, setFileName] = useState<string | null>(null)
  const [preview, setPreview] = useState<MigrationResult | null>(null)
  const [done, setDone] = useState<MigrationResult | null>(null)
  const [error, setError] = useState<string | null>(null)

  const { data: locations } = useQuery({ queryKey: ['locations'], queryFn: () => locationsApi.list().then(r => r.data.data) })
  const places = (locations ?? []).filter(l => l.is_active)
  const placeId = locationId === '' && places.length === 1 ? places[0].id : locationId
  const current = mode === 'excel' ? rows : manual.filter(r => Object.values(r).some(v => String(v ?? '').trim() !== ''))

  const run = useMutation({
    mutationFn: (dryRun: boolean) => productMigrationApi.run({ dry_run: dryRun, location_id: placeId === '' ? undefined : placeId, rows: current }),
    onSuccess: (res, dryRun) => {
      setError(null)
      if (dryRun) { setPreview(res.data.data); return }
      setDone(res.data.data); setPreview(null); setRows([]); setManual([blankRow()]); setFileName(null)
      void qc.invalidateQueries({ queryKey: ['products'] })
      void qc.invalidateQueries({ queryKey: ['categories'] })
      void qc.invalidateQueries({ queryKey: ['stock'] })
    },
    onError: (err) => setError(apiErrorMessage(err, 'Could not check the products.')),
  })

  const downloadSample = async () => {
    const blob = await sampleSheet()
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url; a.download = 'product-migration-sample.xlsx'; a.click()
    URL.revokeObjectURL(url)
  }
  const onFile = async (file: File | undefined) => {
    setPreview(null); setDone(null); setError(null)
    if (!file) return
    try {
      const read = await readSheet(file)
      if (read.length === 0) { setError('The sheet has no product rows.'); return }
      setRows(read); setFileName(file.name)
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Could not read the file. Save it as an Excel (.xlsx) file.')
    }
  }
  const check = () => {
    setDone(null)
    if (places.length > 1 && locationId === '') { setError('Choose where this stock is.'); return }
    if (current.length === 0) { setError(mode === 'excel' ? 'Choose the Excel file first.' : 'Type at least one product.'); return }
    run.mutate(true)
  }
  const setManualCell = (idx: number, key: keyof MigrationRowInput, value: string) => {
    setPreview(null)
    setManual(rs => rs.map((r, j) => j === idx ? { ...r, [key]: value } : r))
  }

  return (
    <div className="space-y-4">
      <div className="rounded-xl border border-warm-200 bg-white p-4 text-sm text-gray-600">
        Bring in the products you already have, with their current stock. Empty quantities and prices are saved as 0; an empty
        wholesale quantity uses your default. Products whose name already exists are skipped.
      </div>

      <div className="flex flex-wrap items-end gap-4">
        <div role="tablist" className="flex gap-2">
          {(['excel', 'manual'] as const).map(m => (
            <button key={m} role="tab" aria-selected={mode === m} onClick={() => { setMode(m); setPreview(null); setError(null) }}
              className={`h-9 rounded-full border px-4 text-sm ${mode === m ? 'border-primary-600 bg-primary-50 text-primary-700' : 'border-gray-200 text-gray-600'}`}>
              {m === 'excel' ? 'Import from Excel' : 'Enter manually'}
            </button>
          ))}
        </div>
        {places.length > 1 && (
          <div>
            <label htmlFor="pm-place" className="block text-xs text-gray-500">Stock is in</label>
            <select id="pm-place" value={locationId} onChange={e => { setLocationId(e.target.value === '' ? '' : Number(e.target.value)); setPreview(null) }}
              className="mt-1 h-9 rounded-md border border-gray-300 px-2 text-sm">
              <option value="">Select…</option>
              {places.map(l => <option key={l.id} value={l.id}>{l.name} ({l.type})</option>)}
            </select>
          </div>
        )}
      </div>

      {mode === 'excel' ? (
        <div className="flex flex-wrap items-center gap-3 rounded-xl border border-warm-200 bg-white p-4">
          <button type="button" onClick={() => void downloadSample()} className="flex h-9 items-center gap-2 rounded-md border border-gray-300 px-3 text-sm hover:bg-gray-50">
            <Download size={14} /> Download sample file
          </button>
          <label className="flex h-9 cursor-pointer items-center gap-2 rounded-md bg-primary-600 px-3 text-sm font-medium text-white hover:bg-primary-700">
            <Upload size={14} /> Choose Excel file
            <input type="file" accept=".xlsx" className="sr-only" aria-label="Excel file" onChange={e => { void onFile(e.target.files?.[0]); e.target.value = '' }} />
          </label>
          {fileName && <span className="text-sm text-gray-600">{fileName}: {rows.length} product row(s)</span>}
        </div>
      ) : (
        <div className="overflow-x-auto rounded-xl border border-warm-200 bg-white p-3">
          <table className="w-full min-w-[900px] text-sm">
            <thead className="text-xs text-gray-500">
              <tr>{MIGRATION_COLUMNS.map(c => <th key={c.key} className="px-1 py-1 text-left font-medium">{c.heading}</th>)}<th /></tr>
            </thead>
            <tbody>
              {manual.map((r, idx) => (
                <tr key={idx}>
                  {MIGRATION_COLUMNS.map(c => (
                    <td key={c.key} className="px-1 py-1">
                      <input aria-label={`${c.heading} ${idx + 1}`} value={String(r[c.key] ?? '')}
                        type={c.key === 'name' || c.key === 'category' ? 'text' : 'number'} min={0}
                        onChange={e => setManualCell(idx, c.key, e.target.value)} className={cell} />
                    </td>
                  ))}
                  <td className="px-1">
                    {manual.length > 1 && (
                      <button type="button" aria-label={`Remove line ${idx + 1}`} onClick={() => { setManual(rs => rs.filter((_, j) => j !== idx)); setPreview(null) }} className="text-gray-300 hover:text-red-500"><Trash2 size={14} /></button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          <button type="button" onClick={() => setManual(rs => [...rs, blankRow()])} className="mt-2 flex items-center gap-1 text-xs font-medium text-primary-700 hover:underline"><Plus size={12} /> Add line</button>
        </div>
      )}

      <div className="flex items-center gap-3">
        <button type="button" onClick={check} disabled={run.isPending} className="h-9 rounded-md border border-primary-600 px-4 text-sm font-medium text-primary-700 disabled:opacity-50">
          {run.isPending && !preview ? 'Checking…' : 'Check'}
        </button>
        {preview && (
          <button type="button" onClick={() => run.mutate(false)} disabled={run.isPending || preview.errors > 0 || preview.new === 0}
            className="h-9 rounded-md bg-primary-600 px-4 text-sm font-medium text-white disabled:opacity-50">
            {run.isPending ? 'Importing…' : `Import ${preview.new} product(s)`}
          </button>
        )}
      </div>

      {error && <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
      {done && (
        <p role="status" className="rounded-md bg-green-50 px-3 py-2 text-sm text-green-800">
          Imported {done.created} product(s) into {done.location.name}{done.skipped > 0 ? `; ${done.skipped} already existed and were skipped` : ''}.
        </p>
      )}

      {preview && (
        <section aria-label="Preview" className="space-y-2 rounded-xl border border-warm-200 bg-white p-4">
          <p className="text-sm text-gray-700">
            Into <span className="font-medium">{preview.location.name}</span>: {preview.new} new, {preview.skipped} skipped, {preview.errors} with errors.
            {preview.new_categories.length > 0 && <> New categories: {preview.new_categories.join(', ')}.</>}
          </p>
          {preview.errors > 0 && <p className="text-sm text-red-600">Fix the lines with errors, then check again.</p>}
          <div className="overflow-x-auto">
            <table className="w-full min-w-[900px] text-sm">
              <thead className="bg-gray-50 text-xs text-gray-500">
                <tr>
                  <th className="px-2 py-1 text-left">Line</th><th className="px-2 py-1 text-left">Product</th><th className="px-2 py-1 text-left">Category</th>
                  <th className="px-2 py-1 text-right">Stock</th><th className="px-2 py-1 text-right">Cost</th><th className="px-2 py-1 text-right">Wholesale</th>
                  <th className="px-2 py-1 text-right">Retail</th><th className="px-2 py-1 text-right">Wholesale qty</th><th className="px-2 py-1 text-left">Result</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100">
                {preview.rows.map(r => (
                  <tr key={r.line} className={r.status === 'error' ? 'bg-red-50/50' : ''}>
                    <td className="px-2 py-1">{r.line}</td>
                    <td className="px-2 py-1">{r.name || '—'}</td>
                    <td className="px-2 py-1">{r.category || '—'}</td>
                    <td className="px-2 py-1 text-right">{Number(r.quantity).toLocaleString('en-US')}</td>
                    <td className="px-2 py-1 text-right">{Number(r.purchase_price).toLocaleString('en-US')}</td>
                    <td className="px-2 py-1 text-right">{Number(r.wholesale_price).toLocaleString('en-US')}</td>
                    <td className="px-2 py-1 text-right">{Number(r.retail_price).toLocaleString('en-US')}</td>
                    <td className="px-2 py-1 text-right">{r.wholesale_threshold}</td>
                    <td className="px-2 py-1">
                      <Badge variant={r.status === 'new' ? 'success' : r.status === 'skip' ? 'default' : 'danger'}>
                        {r.status === 'new' ? 'New' : r.status === 'skip' ? 'Skipped' : 'Error'}
                      </Badge>
                      {[...r.errors, ...(r.note ? [r.note] : []), ...r.warnings].map(m => (
                        <span key={m} className={`block text-xs ${r.errors.includes(m) ? 'text-red-600' : 'text-gray-500'}`}>{m}</span>
                      ))}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </section>
      )}
    </div>
  )
}
