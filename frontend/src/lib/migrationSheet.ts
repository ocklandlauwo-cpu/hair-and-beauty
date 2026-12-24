import { MIGRATION_COLUMNS, type MigrationRowInput } from '@/api/productMigration'

/**
 * Reads and writes the product migration sheet in the browser (exceljs, loaded only here).
 * Columns are found by their heading (letter case and spaces ignored), so their order may change.
 */
const norm = (s: unknown) => String(s ?? '').toLowerCase().replace(/[^a-z]/g, '')

/** The sample sheet, with the headings and one example row. */
export async function sampleSheet(): Promise<Blob> {
  const { Workbook } = await import('exceljs')
  const wb = new Workbook()
  const ws = wb.addWorksheet('Products')
  ws.addRow(MIGRATION_COLUMNS.map(c => c.heading))
  ws.addRow(['Shampoo 500ml', 'Hair Care', 24, 4500, 5500, 6000, 12])
  ws.getRow(1).font = { bold: true }
  ws.columns.forEach(col => { col.width = 24 })
  const buffer = await wb.xlsx.writeBuffer()
  return new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' })
}

/** The rows of the first sheet; throws a readable message when a heading is missing. */
export async function readSheet(file: File): Promise<MigrationRowInput[]> {
  const { Workbook } = await import('exceljs')
  const wb = new Workbook()
  await wb.xlsx.load(await blobBuffer(file))
  const ws = wb.worksheets[0]
  if (!ws) throw new Error('The file has no sheet.')

  const headings = new Map<string, number>()
  ws.getRow(1).eachCell((cell, col) => headings.set(norm(cellValue(cell.value)), col))
  const columns = MIGRATION_COLUMNS.map(c => ({ key: c.key, col: headings.get(norm(c.heading)) }))
  const missing = MIGRATION_COLUMNS.filter((_, i) => columns[i].col === undefined && i < 2).map(c => c.heading)
  if (missing.length > 0) throw new Error(`The first row must have the headings of the sample file. Missing: ${missing.join(', ')}.`)

  const rows: MigrationRowInput[] = []
  ws.eachRow((row, n) => {
    if (n === 1) return
    const out: Record<string, string> = {}
    for (const { key, col } of columns) out[key] = col === undefined ? '' : String(cellValue(row.getCell(col).value) ?? '').trim()
    if (Object.values(out).some(v => v !== '')) rows.push(out as unknown as MigrationRowInput)
  })
  return rows
}

/** A cell's plain value (formula results, rich text and hyperlinks included). */
function cellValue(v: unknown): unknown {
  if (v && typeof v === 'object') {
    const o = v as { result?: unknown; richText?: Array<{ text: string }>; text?: string }
    if ('result' in o) return o.result
    if (o.richText) return o.richText.map(t => t.text).join('')
    if ('text' in o) return o.text
  }
  return v
}

/** A blob's bytes (FileReader where Blob.arrayBuffer is missing, e.g. older browsers and jsdom). */
export function blobBuffer(blob: Blob): Promise<ArrayBuffer> {
  if (typeof blob.arrayBuffer === 'function') return blob.arrayBuffer()
  return new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(reader.result as ArrayBuffer)
    reader.onerror = () => reject(reader.error)
    reader.readAsArrayBuffer(blob)
  })
}
