import { describe, it, expect } from 'vitest'
import { reportColumns } from './SalesReportPage'
import type { DailySalesRow, SalesReportMeta } from '@/api/bank'

const meta: SalesReportMeta = {
  payment_methods: [
    { code: 'nmb', name: 'NMB Bank', type: 'bank', is_active: true, sort_order: 1 },
    { code: 'airtel', name: 'Airtel', type: 'mobile_money', is_active: true, sort_order: 2 },
    { code: 'cash', name: 'Cash', type: 'cash', is_active: true, sort_order: 5 },
  ],
  deposit_channels: [
    { channel: 'nmb', name: 'NMB Bank' }, { channel: 'cash', name: 'Cash' },
    { channel: 'mobile', name: 'Mobile money' }, { channel: 'saloon', name: 'Saloon' },
    { channel: 'crdb', name: 'CRDB' },
  ],
  totals: {
    sales_count: 1, saloon_count: 0,
    methods: { nmb: '7000.00', airtel: '3000.00', cash: '15000.00' },
    by_type: { mobile_money: '3000.00', bank: '7000.00', cash: '15000.00', other: '0.00' },
    saloon: '0.00', total: '25000.00',
  },
}

const row = {
  methods: { nmb: '7000.00', airtel: '3000.00', cash: '15000.00' },
  by_type: { mobile_money: '3000.00', bank: '7000.00', cash: '15000.00', other: '0.00' },
  saloon: '0.00',
} as unknown as DailySalesRow

describe('Sales report columns', () => {
  it('builds columns from the report metadata with current names and deposit channels', () => {
    const cols = reportColumns(meta)
    expect(cols.map(c => c.label)).toEqual(['Airtel', 'Mobile money total', 'NMB Bank', 'Cash', 'Saloon', 'CRDB'])
    expect(cols.map(c => c.channel)).toEqual([null, 'mobile', 'nmb', 'cash', 'saloon', 'crdb'])
    expect(cols.map(c => c.amount(row))).toEqual([3000, 3000, 7000, 15000, 0, 0])
    expect(cols[2].typeLabel).toBe('Bank')
    expect(cols[2].total).toBe(7000)
  })
})
