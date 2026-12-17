import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { bankApi } from '@/api/bank'
import { darToday } from '@/api/rent'

export type BankEntryKind = 'deposit' | 'withdrawal'

/** Today in Dar es Salaam (not UTC, which is still yesterday until 03:00). */
const todayStr = () => darToday()

const COPY: Record<BankEntryKind, { title: string; aria: string; save: string; fail: string }> = {
  deposit: { title: 'Record Bank Deposit', aria: 'Record bank deposit', save: 'Save Deposit', fail: 'Failed to record deposit.' },
  withdrawal: { title: 'Record Bank Withdrawal', aria: 'Record bank withdrawal', save: 'Save Withdrawal', fail: 'Failed to record withdrawal.' },
}

/**
 * Record money put into (deposit) or taken out of (withdrawal) the bank: amount, date, reason.
 * Refreshes the bank summary and the transaction list on save.
 */
export default function RecordBankEntryModal({ kind, onClose }: { kind: BankEntryKind; onClose: () => void }) {
  const qc = useQueryClient()
  const [amount, setAmount] = useState('')
  const [date, setDate] = useState(todayStr)
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)
  const copy = COPY[kind]

  const mutation = useMutation({
    mutationFn: (): Promise<unknown> => {
      const base = { amount: Number(amount), reason: reason.trim() }
      return kind === 'deposit'
        ? bankApi.recordManualDeposit({ ...base, deposit_date: date })
        : bankApi.recordWithdrawal({ ...base, withdrawal_date: date })
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['bank-summary'] })
      qc.invalidateQueries({ queryKey: ['bank-transactions'] })
      onClose()
    },
    onError: err => setError(isAxiosError(err) && err.response?.data?.message ? err.response.data.message : copy.fail),
  })

  const canSubmit = Number(amount) > 0 && !!date && reason.trim().length > 0

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/30 p-4" role="dialog" aria-modal="true" aria-label={copy.aria}>
      <div className="w-full max-w-sm rounded-lg bg-white p-6 shadow-lg space-y-4">
        <h2 className="text-sm font-semibold text-gray-900">{copy.title}</h2>
        <div>
          <label htmlFor="be-amount" className="block text-xs font-medium text-gray-500 mb-1">Amount (TZS)</label>
          <input id="be-amount" type="number" min="0" step="0.01" value={amount} onChange={e => setAmount(e.target.value)}
            className="w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
        <div>
          <label htmlFor="be-date" className="block text-xs font-medium text-gray-500 mb-1">Date</label>
          <input id="be-date" type="date" max={todayStr()} value={date} onChange={e => setDate(e.target.value)}
            className="w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
        <div>
          <label htmlFor="be-reason" className="block text-xs font-medium text-gray-500 mb-1">Reason</label>
          <input id="be-reason" type="text" maxLength={255} value={reason} onChange={e => setReason(e.target.value)}
            className="w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
        {error && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
        <div className="flex gap-3">
          <button onClick={onClose} className="flex-1 rounded-md border border-gray-200 h-10 text-sm hover:bg-gray-50">Cancel</button>
          <button
            disabled={!canSubmit || mutation.isPending}
            onClick={() => mutation.mutate()}
            className="flex-1 rounded-md bg-primary-600 h-10 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50"
          >
            {mutation.isPending ? 'Saving…' : copy.save}
          </button>
        </div>
      </div>
    </div>
  )
}
