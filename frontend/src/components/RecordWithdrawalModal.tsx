import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { bankApi } from '@/api/bank'

const todayStr = () => new Date().toISOString().split('T')[0]

/** The Record Bank Withdrawal dialog; refreshes the bank summary and transaction list on save. */
export default function RecordWithdrawalModal({ onClose }: { onClose: () => void }) {
  const qc = useQueryClient()
  const [amount, setAmount] = useState('')
  const [date, setDate] = useState(todayStr)
  const [reason, setReason] = useState('')
  const [error, setError] = useState<string | null>(null)

  const mutation = useMutation({
    mutationFn: () => bankApi.recordWithdrawal({ amount: Number(amount), withdrawal_date: date, reason: reason.trim() }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['bank-summary'] })
      qc.invalidateQueries({ queryKey: ['bank-transactions'] })
      onClose()
    },
    onError: err => setError(isAxiosError(err) && err.response?.data?.message ? err.response.data.message : 'Failed to record withdrawal.'),
  })

  const canSubmit = Number(amount) > 0 && !!date && reason.trim().length > 0

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/30 p-4" role="dialog" aria-modal="true" aria-label="Record bank withdrawal">
      <div className="w-full max-w-sm rounded-lg bg-white p-6 shadow-lg space-y-4">
        <h2 className="text-sm font-semibold text-gray-900">Record Bank Withdrawal</h2>
        <div>
          <label htmlFor="bw-amount" className="block text-xs font-medium text-gray-500 mb-1">Amount (TZS)</label>
          <input id="bw-amount" type="number" min="0" step="0.01" value={amount} onChange={e => setAmount(e.target.value)}
            className="w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
        <div>
          <label htmlFor="bw-date" className="block text-xs font-medium text-gray-500 mb-1">Date</label>
          <input id="bw-date" type="date" max={todayStr()} value={date} onChange={e => setDate(e.target.value)}
            className="w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        </div>
        <div>
          <label htmlFor="bw-reason" className="block text-xs font-medium text-gray-500 mb-1">Reason</label>
          <input id="bw-reason" type="text" maxLength={255} value={reason} onChange={e => setReason(e.target.value)}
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
            {mutation.isPending ? 'Saving…' : 'Save Withdrawal'}
          </button>
        </div>
      </div>
    </div>
  )
}
