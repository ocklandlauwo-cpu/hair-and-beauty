import api from '@/lib/axios'

/** Product migration: existing products with their current stock (Excel or typed). */
export interface MigrationRowInput {
  name: string
  category: string
  quantity?: string | number | null
  purchase_price?: string | number | null
  wholesale_price?: string | number | null
  retail_price?: string | number | null
  wholesale_threshold?: string | number | null
}

export interface MigrationRowResult {
  line: number
  name: string
  category: string
  quantity: string
  purchase_price: string
  wholesale_price: string
  retail_price: string
  wholesale_threshold: number
  status: 'new' | 'skip' | 'error'
  note: string | null
  errors: string[]
  warnings: string[]
}

export interface MigrationResult {
  location: { id: number; name: string; type: string }
  new: number
  skipped: number
  errors: number
  new_categories: string[]
  rows: MigrationRowResult[]
  /** Only after an import. */
  created?: number
}

export const productMigrationApi = {
  run: (data: { dry_run: boolean; location_id?: number; rows: MigrationRowInput[] }) =>
    api.post<{ data: MigrationResult }>('/products/migrate', data),
}

/** The sample sheet's columns, in order (also the headings read back from an upload). */
export const MIGRATION_COLUMNS: Array<{ key: keyof MigrationRowInput; heading: string }> = [
  { key: 'name', heading: 'Product name' },
  { key: 'category', heading: 'Category' },
  { key: 'quantity', heading: 'Stock current Quantity' },
  { key: 'purchase_price', heading: 'Purchasing price' },
  { key: 'wholesale_price', heading: 'Selling price (Wholesale)' },
  { key: 'retail_price', heading: 'Selling price (Retail)' },
  { key: 'wholesale_threshold', heading: 'Quantity Wholesale' },
]
