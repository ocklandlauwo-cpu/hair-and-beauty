import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within, fireEvent } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { productMigrationApi, type MigrationResult } from '@/api/productMigration'
import { blobBuffer, readSheet, sampleSheet } from '@/lib/migrationSheet'
import { makeEntitlements, signIn } from '@/test/entitlements'
import ProductMigrationTab from './ProductMigrationTab'

vi.setConfig({ testTimeout: 20_000 })

vi.mock('@/api/productMigration', async (orig) => ({
  ...(await orig<typeof import('@/api/productMigration')>()),
  productMigrationApi: { run: vi.fn() },
}))
vi.mock('@/api/locations', () => ({
  locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [
    { id: 1, name: 'Main Store', type: 'store', is_active: true }, { id: 4, name: 'Kariakoo', type: 'shop', is_active: true },
  ] } })) },
}))

const preview: MigrationResult = {
  location: { id: 1, name: 'Main Store', type: 'store' }, new: 1, skipped: 0, errors: 0, new_categories: ['Hair Care'],
  rows: [{ line: 1, name: 'Shampoo', category: 'Hair Care', quantity: '24.000', purchase_price: '4500.00', wholesale_price: '0.00', retail_price: '6000.00',
    wholesale_threshold: 12, status: 'new', note: null, errors: [], warnings: ['A selling price is 0: set it before selling.'] }],
}

function wrap(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

async function asFile(blob: Blob, name = 'products.xlsx'): Promise<File> {
  return new File([await blobBuffer(blob)], name)
}

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  signIn('admin', makeEntitlements())
})

describe('Migration sheet', () => {
  it('reads back the sample file', async () => {
    const rows = await readSheet(await asFile(await sampleSheet()))
    expect(rows).toEqual([{
      name: 'Shampoo 500ml', category: 'Hair Care', quantity: '24', purchase_price: '4500',
      wholesale_price: '5500', retail_price: '6000', wholesale_threshold: '12',
    }])
  })

  it('finds columns by heading in any order and letter case, and names a missing heading', async () => {
    const { Workbook } = await import('exceljs')
    const wb = new Workbook()
    const ws = wb.addWorksheet('S')
    ws.addRow(['CATEGORY', 'selling price (retail)', 'Product Name'])
    ws.addRow(['Wigs', 15000, 'Bob wig'])
    ws.addRow([])
    const rows = await readSheet(await asFile(new Blob([await wb.xlsx.writeBuffer()])))
    expect(rows).toEqual([{ name: 'Bob wig', category: 'Wigs', quantity: '', purchase_price: '', wholesale_price: '', retail_price: '15000', wholesale_threshold: '' }])

    const bad = new Workbook()
    bad.addWorksheet('S').addRow(['Name only'])
    await expect(readSheet(await asFile(new Blob([await bad.xlsx.writeBuffer()])))).rejects.toThrow('Missing: Product name, Category')
  })
})

describe('Migration tab', () => {
  it('checks typed products, shows the preview, then imports them into the chosen place', async () => {
    vi.mocked(productMigrationApi.run).mockResolvedValueOnce({ data: { data: preview } } as never)
      .mockResolvedValueOnce({ data: { data: { ...preview, created: 1 } } } as never)
    wrap(<ProductMigrationTab />)
    const user = userEvent.setup()
    await user.click(screen.getByRole('tab', { name: 'Enter manually' }))
    await user.type(screen.getByLabelText('Product name 1'), 'Shampoo')
    await user.type(screen.getByLabelText('Category 1'), 'Hair Care')
    await user.type(screen.getByLabelText('Stock current Quantity 1'), '24')
    await user.click(screen.getByRole('button', { name: 'Check' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Choose where this stock is.')

    await within(screen.getByLabelText('Stock is in')).findByRole('option', { name: 'Main Store (store)' })
    await user.selectOptions(screen.getByLabelText('Stock is in'), '1')
    await user.click(screen.getByRole('button', { name: 'Check' }))
    await waitFor(() => expect(productMigrationApi.run).toHaveBeenCalledWith({
      dry_run: true, location_id: 1,
      rows: [{ name: 'Shampoo', category: 'Hair Care', quantity: '24', purchase_price: '', wholesale_price: '', retail_price: '', wholesale_threshold: '' }],
    }))
    const table = await screen.findByRole('region', { name: 'Preview' })
    expect(within(table).getByText('A selling price is 0: set it before selling.')).toBeInTheDocument()
    expect(within(table).getByText(/New categories: Hair Care/)).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Import 1 product(s)' }))
    await waitFor(() => expect(productMigrationApi.run).toHaveBeenLastCalledWith(expect.objectContaining({ dry_run: false, location_id: 1 })))
    expect(await screen.findByRole('status')).toHaveTextContent('Imported 1 product(s) into Main Store')
  })

  it('reads an uploaded file and blocks the import while lines have errors', async () => {
    vi.mocked(productMigrationApi.run).mockResolvedValue({ data: { data: { ...preview, new: 0, errors: 1,
      rows: [{ ...preview.rows[0], status: 'error', errors: ['Category is empty.'] }] } } } as never)
    wrap(<ProductMigrationTab />)
    const user = userEvent.setup()
    fireEvent.change(screen.getByLabelText('Excel file'), { target: { files: [await asFile(await sampleSheet())] } })
    expect(await screen.findByText(/products.xlsx: 1 product row/)).toBeInTheDocument()
    await within(screen.getByLabelText('Stock is in')).findByRole('option', { name: 'Kariakoo (shop)' })
    await user.selectOptions(screen.getByLabelText('Stock is in'), '4')
    await user.click(screen.getByRole('button', { name: 'Check' }))
    expect(await screen.findByText('Category is empty.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Import 0 product(s)' })).toBeDisabled()
  })
})
