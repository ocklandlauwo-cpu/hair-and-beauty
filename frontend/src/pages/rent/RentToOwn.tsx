import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { darToday, fieldErrorsOf, fmtMoney, rentApi, type RentAgreementDetail } from '@/api/rent'

/** Rent-to-own: the contract's progress on the agreement page, and the ownership transfer. */
export function ContractCard({ a, canTransfer, onTransfer }: { a: RentAgreementDetail; canTransfer: boolean; onTransfer: () => void }) {
  const c = a.contract
  if (!c) return null
  const instalments = c.total - c.purchase_deposit
  const paidTowards = c.purchase_deposit + Math.min(a.paid, instalments)
  const pct = c.total > 0 ? Math.min(100, Math.round((paidTowards / c.total) * 100)) : 0

  return (
    <section aria-label="Rent-to-own contract" className="space-y-3 rounded-2xl border border-primary-200 bg-primary-50/40 p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="text-base font-semibold text-gray-900">Rent-to-own contract</h2>
        {a.status === 'active' && c.paid_off && canTransfer && (
          <button type="button" onClick={onTransfer} className={primaryButton}>Transfer ownership</button>
        )}
      </div>
      <div>
        <div className="h-3 w-full overflow-hidden rounded-full bg-white" role="progressbar" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100} aria-label="Paid toward the contract">
          <div className="h-full rounded-full bg-primary-600" style={{ width: `${pct}%` }} />
        </div>
        <p className="mt-1 text-sm text-gray-700">Paid {pct}% of {fmtMoney(c.total)}</p>
      </div>
      <dl className="grid grid-cols-2 gap-x-4 gap-y-1 text-sm md:grid-cols-4">
        <div><dt className="text-gray-500">Contract total</dt><dd className="font-medium">{fmtMoney(c.total)}</dd></div>
        <div><dt className="text-gray-500">Purchase deposit</dt><dd className="font-medium">{fmtMoney(c.purchase_deposit)}</dd></div>
        <div><dt className="text-gray-500">Remaining to own</dt><dd className={`font-semibold ${c.remaining > 0 ? 'text-gray-900' : 'text-green-700'}`}>{fmtMoney(c.remaining)}</dd></div>
        <div>
          <dt className="text-gray-500">{c.paid_off ? 'Status' : 'Expected payoff'}</dt>
          <dd className="font-medium">{c.paid_off ? 'Fully paid' : (c.expected_payoff_on ?? '—')}</dd>
        </div>
        {c.cash_value !== null && (
          <div><dt className="text-gray-500">Cash value</dt><dd>{fmtMoney(c.cash_value)} <span className="text-xs text-gray-500">(margin {fmtMoney(c.total - c.cash_value)})</span></dd></div>
        )}
      </dl>
      {c.overpaid > 0 && (
        <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">Paid {fmtMoney(c.overpaid)} more than the contract: refund or adjust it with the driver.</p>
      )}
      {a.status === 'active' && c.paid_off && !canTransfer && (
        <p className="text-sm text-gray-600">Fully paid. Someone allowed to manage rent and vehicles can transfer ownership.</p>
      )}
      {a.transfer && (
        <p className="rounded-lg bg-green-50 px-3 py-2 text-sm text-green-900">
          Ownership transferred on {a.transfer.transferred_on}{a.transfer.by?.name ? ` by ${a.transfer.by.name}` : ''} · {a.transfer.reference}
          {a.transfer.notes && <span className="block text-green-800">{a.transfer.notes}</span>}
        </p>
      )}
    </section>
  )
}

export function TransferDialog({ a, onClose }: { a: RentAgreementDetail; onClose: () => void }) {
  const qc = useQueryClient()
  const today = darToday()
  const [on, setOn] = useState(today)
  const [reference, setReference] = useState('')
  const [notes, setNotes] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})

  const save = useMutation({
    mutationFn: () => rentApi.transferOwnership(a.id, { transferred_on: on, reference: reference.trim(), notes: notes.trim() || null }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['rent'] })
      qc.invalidateQueries({ queryKey: ['vehicles'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      toast.success('Ownership transferred. The vehicle now belongs to the driver.')
      onClose()
    },
    onError: err => setErrors(fieldErrorsOf(err) ?? { reference: apiErrorMessage(err, 'Could not transfer ownership.') }),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const errs: Record<string, string> = {}
    if (!on || on > today) errs.transferred_on = 'The transfer date cannot be in the future.'
    if (!reference.trim()) errs.reference = 'Give the reference of the transfer document or receipt.'
    setErrors(errs)
    if (Object.keys(errs).length === 0) save.mutate()
  }

  return (
    <Modal title="Transfer ownership" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <p className="text-sm text-gray-600">
          {a.vehicle?.plate_number} goes to {a.driver?.full_name}. The assignment and this agreement end, and the vehicle leaves your fleet (its history stays).
        </p>
        <Field id="tr-on" label="Transfer date" error={errors.transferred_on}>
          <input id="tr-on" type="date" value={on} min={a.starts_on} max={today} onChange={e => setOn(e.target.value)} className={inputClass} />
        </Field>
        <Field id="tr-ref" label="Reference (sale document, receipt)" error={errors.reference ?? errors.agreement}>
          <input id="tr-ref" value={reference} maxLength={200} onChange={e => setReference(e.target.value)} className={inputClass} />
        </Field>
        <Field id="tr-notes" label="Notes (optional)" error={errors.notes}>
          <textarea id="tr-notes" rows={2} maxLength={2000} value={notes} onChange={e => setNotes(e.target.value)} className={inputClass} />
        </Field>
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>Transfer ownership</button>
        </div>
      </form>
    </Modal>
  )
}
