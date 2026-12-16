import api from '@/lib/axios'

export interface BankDepositInfo {
  id: number
  amount: string
  slip_reference: string | null
  verified_at: string
  verified_by_name: string | null
}

/** A deposit channel: `saloon`, `mobile` (every mobile money method together) or a bank/cash method code. */
export type DepositChannel = string

export interface DailySalesRow {
  sale_date: string
  location_id: number
  location_name: string
  sales_count: number
  saloon_count: number
  /** Sales per payment method code (one key per `meta.payment_methods` column). */
  methods: Record<string, string>
  by_type: { mobile_money: string; bank: string; cash: string; other: string }
  saloon: string
  total: string
  /** One key per `meta.deposit_channels` channel; null when not verified. */
  deposits: Record<DepositChannel, BankDepositInfo | null>
}

export interface SalesReportMethod {
  code: string
  name: string
  type: 'mobile_money' | 'bank' | 'cash' | null
  is_active: boolean
  sort_order: number | null
}

export interface SalesReportMeta {
  payment_methods: SalesReportMethod[]
  deposit_channels: { channel: DepositChannel; name: string }[]
  totals: {
    sales_count: number
    saloon_count: number
    methods: Record<string, string>
    by_type: DailySalesRow['by_type']
    saloon: string
    total: string
  }
}

export interface BankWithdrawal {
  id: number
  amount: string
  withdrawal_date: string
  reason: string
}

export interface BankSummary {
  money_in: string
  money_out: string
  current_amount: string
  recent_withdrawals: BankWithdrawal[]
}

export type BankDirection = 'all' | 'in' | 'out'

/** One bank movement: a verified deposit (in) or a recorded withdrawal (out). */
export interface BankTransaction {
  direction: 'in' | 'out'
  /** sales: a verified sales deposit; manual: money put in by hand; withdrawal: money taken out. */
  source?: 'sales' | 'manual' | 'withdrawal'
  id: number
  date: string
  amount: string
  /** Sales deposit: the channel name (Cash, NMB, Mobile money, Saloon). Manual deposit / withdrawal: the reason. */
  description: string
  channel: string | null
  slip_reference: string | null
  location_id: number | null
  location_name: string | null
  by_name: string | null
}

export interface BankTransactionsMeta {
  money_in: string
  money_out: string
  net: string
  current_page: number
  last_page: number
  per_page: number
  total: number
}

export const bankApi = {
  salesReport: (params: { from: string; to: string; location_id?: number | '' }) =>
    api.get<{ data: DailySalesRow[]; meta: SalesReportMeta }>('/reports/sales', { params }),
  verifyDeposit: (data: { location_id: number; deposit_date: string; channel: DepositChannel; slip_reference?: string }) =>
    api.post<{ data: { id: number; amount: string } }>('/bank-deposits', data),
  unverifyDeposit: (id: number) =>
    api.delete(`/bank-deposits/${id}`),
  summary: () =>
    api.get<{ data: BankSummary }>('/bank/summary'),
  transactions: (params: { from: string; to: string; direction: BankDirection; page?: number }) =>
    api.get<{ data: BankTransaction[]; meta: BankTransactionsMeta }>('/bank/transactions', { params }),
  recordManualDeposit: (data: { amount: number; deposit_date: string; reason: string }) =>
    api.post<{ data: { id: number; amount: string; deposit_date: string; reason: string } }>('/bank-manual-deposits', data),
  recordWithdrawal: (data: { amount: number; withdrawal_date: string; reason: string }) =>
    api.post<{ data: BankWithdrawal }>('/bank-withdrawals', data),
}
