import { useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { darToday, fieldErrorsOf, fmtMoney, rentApi } from '@/api/rent'
import { usePermissions } from '@/hooks/usePermissions'

export const WAITS_FOR_APPROVAL = 'This payment will wait for approval before it counts.'

/** Records a rent payment; with no `agreementId` the user first picks the agreement (search driver or plate). */
export default function RecordPaymentDialog({ agreementId, onClose }: { agreementId?: number; onClose: () => void }) {
  const qc = useQueryClient()
  const { can } = usePermissions()
  const canApprove = can('payments.approve')
  const today = darToday()
  const [picked, setPicked] = useState(agreementId ? String(agreementId) : '')
  const [search, setSearch] = useState('')
  const [amount, setAmount] = useState('')
  const [paidOn, setPaidOn] = useState(today)
  const [method, setMethod] = useState('')
  const [reference, setReference] = useState('')
  const [notes, setNotes] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)

  const { data: agreements } = useQuery({
    queryKey: ['rent', 'agreements', 'pick'],
    queryFn: () => rentApi.listAgreements({ status: 'all' }).then(r => r.data.data),
    enabled: !agreementId,
  })
  const { data: methods } = useQuery({
    queryKey: ['payment-methods'],
    queryFn: () => paymentMethodsApi.list().then(r => r.data.data),
    staleTime: 5 * 60_000,
  })
  const activeMethods = (methods ?? []).filter(m => m.is_active)

  const options = useMemo(() => {
    const q = search.trim().toLowerCase().replace(/\s+/g, '')
    return (agreements ?? []).filter(a => !q
      || (a.driver?.full_name ?? '').toLowerCase().replace(/\s+/g, '').includes(q)
      || (a.vehicle?.plate_number ?? '').toLowerCase().includes(q))
  }, [agreements, search])

  const record = useMutation({
    mutationFn: () => rentApi.recordPayment({
      rental_agreement_id: Number(picked),
      amount: Number(amount),
      paid_on: paidOn,
      payment_method: method,
      reference: reference.trim().replace(/\s+/g, ' ') || null,
      notes: notes.trim() || null,
    }),
    onSuccess: res => {
      qc.invalidateQueries({ queryKey: ['rent'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      qc.invalidateQueries({ queryKey: ['sms-usage'] })
      const p = res.data.data
      toast.success(p.status === 'pending'
        ? 'Payment recorded. It is waiting for approval.'
        : `Payment recorded. Receipt ${p.receipt_no}.`)
      if (res.data.sms_notice) toast.warning(res.data.sms_notice)
      onClose()
    },
    onError: err => {
      const fe = fieldErrorsOf(err)
      if (fe) { setErrors(fe); setError(null) } else setError(apiErrorMessage(err, 'Could not record the payment.'))
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)
    const errs: Record<string, string> = {}
    if (!picked) errs.rental_agreement_id = 'Choose the driver and vehicle.'
    const n = Number(amount)
    if (amount.trim() === '' || !Number.isFinite(n) || n <= 0) errs.amount = 'Enter an amount above 0.'
    if (!paidOn || paidOn > today) errs.paid_on = 'The payment date cannot be in the future.'
    if (!method) errs.payment_method = 'Choose how it was paid.'
    setErrors(errs)
    if (Object.keys(errs).length === 0) record.mutate()
  }

  return (
    <Modal title="Record rent payment" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        {!agreementId && (
          <>
            <Field id="rp-search" label="Find driver or plate">
              <input id="rp-search" type="search" value={search} onChange={e => setSearch(e.target.value)} className={inputClass} />
            </Field>
            <Field id="rp-agreement" label="Agreement" error={errors.rental_agreement_id}>
              <select id="rp-agreement" value={picked} onChange={e => setPicked(e.target.value)} className={inputClass}>
                <option value="">Select…</option>
                {options.map(a => (
                  <option key={a.id} value={a.id}>
                    {a.driver?.full_name ?? '—'} · {a.vehicle?.plate_number ?? '—'}{a.status === 'ended' ? ' (ended)' : ''}{a.arrears > 0 ? ` · owes ${fmtMoney(a.arrears)}` : ''}
                  </option>
                ))}
              </select>
            </Field>
          </>
        )}
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field id="rp-amount" label="Amount (TZS)" error={errors.amount}>
            <input id="rp-amount" type="number" min="0" step="1" inputMode="numeric" value={amount} onChange={e => setAmount(e.target.value)} className={inputClass} />
          </Field>
          <Field id="rp-date" label="Paid on" error={errors.paid_on}>
            <input id="rp-date" type="date" value={paidOn} max={today} onChange={e => setPaidOn(e.target.value)} className={inputClass} />
          </Field>
          <Field id="rp-method" label="Payment method" error={errors.payment_method}>
            <select id="rp-method" value={method} onChange={e => setMethod(e.target.value)} className={inputClass}>
              <option value="">Select…</option>
              {activeMethods.map(m => <option key={m.code} value={m.code}>{m.name}</option>)}
            </select>
          </Field>
          <Field id="rp-reference" label="Reference (optional)" error={errors.reference}>
            <input id="rp-reference" value={reference} maxLength={100} onChange={e => setReference(e.target.value)} className={inputClass} />
          </Field>
        </div>
        <Field id="rp-notes" label="Notes (optional)" error={errors.notes}>
          <textarea id="rp-notes" rows={2} value={notes} onChange={e => setNotes(e.target.value)} className={inputClass} />
        </Field>
        {!canApprove && <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{WAITS_FOR_APPROVAL}</p>}
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={record.isPending} className={primaryButton}>Record payment</button>
        </div>
      </form>
    </Modal>
  )
}
