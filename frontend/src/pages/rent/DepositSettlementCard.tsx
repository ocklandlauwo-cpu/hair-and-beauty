import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { darToday, fieldErrorsOf, fmtMoney, rentApi, type RentAgreementDetail } from '@/api/rent'
import { Field, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'

const OUTCOME: Record<string, string> = {
  refunded: 'Refunded in full',
  deducted: 'Part refunded',
  forfeited: 'Forfeited',
}

/** SRS decision 8: settle the security deposit once the agreement has ended (refund, deduct or forfeit). */
export default function DepositSettlementCard({ agreement, canManage }: { agreement: RentAgreementDetail; canManage: boolean }) {
  const qc = useQueryClient()
  const deposit = agreement.deposit_amount
  const settled = agreement.deposit_settlement ?? null
  const today = darToday()
  const [open, setOpen] = useState(false)
  const [refunded, setRefunded] = useState(String(deposit))
  const [reason, setReason] = useState('')
  const [settledOn, setSettledOn] = useState(today)
  const [errors, setErrors] = useState<Record<string, string>>({})

  const save = useMutation({
    mutationFn: () => rentApi.settleDeposit(agreement.id, { refunded: Number(refunded), reason: reason.trim() || null, settled_on: settledOn }),
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['rent'] })
      setOpen(false)
      toast.success('Deposit settled.')
    },
    onError: err => {
      const fe = fieldErrorsOf(err)
      if (fe) setErrors(fe)
      else toast.error(apiErrorMessage(err, 'Could not settle the deposit.'))
    },
  })

  if (!(deposit > 0) || agreement.status === 'cancelled') return null

  const kept = Math.max(0, deposit - (Number(refunded) || 0))

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const errs: Record<string, string> = {}
    const r = Number(refunded)
    if (refunded.trim() === '' || !(r >= 0)) errs.refunded = 'Enter the amount refunded (0 or more).'
    else if (r > deposit) errs.refunded = `The refund cannot be more than the deposit (${fmtMoney(deposit)}).`
    if (r < deposit && !reason.trim()) errs.reason = 'Say why part or all of the deposit is kept.'
    if (!settledOn || settledOn > today) errs.settled_on = 'The settlement date cannot be in the future.'
    setErrors(errs)
    if (Object.keys(errs).length === 0) save.mutate()
  }

  return (
    <section className="space-y-2 rounded-2xl border border-warm-200 bg-white p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="text-sm font-semibold text-gray-900">Security deposit</h2>
        {!settled && canManage && agreement.status !== 'active' && !open && (
          <button type="button" className={primaryButton} onClick={() => setOpen(true)}>Settle deposit</button>
        )}
      </div>

      {settled ? (
        <p className="text-sm text-gray-700">
          <span className="font-semibold">{OUTCOME[settled.outcome] ?? settled.outcome}</span> on {settled.settled_on}
          {settled.by ? ` by ${settled.by}` : ''}: refunded {fmtMoney(settled.refunded)}
          {settled.deducted > 0 ? `, kept ${fmtMoney(settled.deducted)}` : ''} of {fmtMoney(deposit)}.
          {settled.reason && <span className="block text-gray-500">Reason: {settled.reason}</span>}
        </p>
      ) : (
        <p className="text-sm text-gray-600">
          {fmtMoney(deposit)} held.{' '}
          {agreement.status === 'active' ? 'Settle it when the agreement ends.' : 'Not settled yet.'}
        </p>
      )}

      {open && !settled && (
        <form onSubmit={submit} className="grid grid-cols-1 gap-3 rounded-xl bg-warm-50 p-3 sm:grid-cols-2">
          <Field id="ds-refunded" label="Refunded to the driver (TZS)" error={errors.refunded}>
            <input id="ds-refunded" type="number" min="0" step="1" value={refunded} onChange={e => setRefunded(e.target.value)} className={inputClass} />
          </Field>
          <Field id="ds-date" label="Date settled" error={errors.settled_on}>
            <input id="ds-date" type="date" value={settledOn} min={agreement.ends_on ?? undefined} max={today} onChange={e => setSettledOn(e.target.value)} className={inputClass} />
          </Field>
          <div className="sm:col-span-2">
            <Field id="ds-reason" label={kept > 0 ? `Reason for keeping ${fmtMoney(kept)}` : 'Reason (optional)'} error={errors.reason}>
              <input id="ds-reason" type="text" maxLength={1000} value={reason} onChange={e => setReason(e.target.value)} className={inputClass} />
            </Field>
          </div>
          <p className="text-xs text-gray-500 sm:col-span-2">This is recorded once and cannot be changed afterwards.</p>
          <div className="flex gap-2 sm:col-span-2">
            <button type="button" className={secondaryButton} onClick={() => { setOpen(false); setErrors({}) }}>Cancel</button>
            <button type="submit" className={primaryButton} disabled={save.isPending}>{save.isPending ? 'Saving…' : 'Settle deposit'}</button>
          </div>
        </form>
      )}
    </section>
  )
}
