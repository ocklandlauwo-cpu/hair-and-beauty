import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { MONTH_DAYS, WEEKDAYS, darToday, fieldErrorsOf, rentApi, type CorrectionInput, type RentAgreementDetail, type RentFrequency } from '@/api/rent'

interface TermDraft { id: number; effective_from: string; amount: string; frequency: RentFrequency; due_weekday: string; due_day: string; grace_days: string }

/** Fixes past rent: start date and each term's values. Only changed fields are sent; a reason is required and audited. */
export default function CorrectAgreementDialog({ agreement, onClose }: { agreement: RentAgreementDetail; onClose: () => void }) {
  const qc = useQueryClient()
  const today = darToday()
  const original: TermDraft[] = agreement.terms.map(t => ({
    id: t.id, effective_from: t.effective_from, amount: String(t.amount), frequency: t.frequency,
    due_weekday: t.due_weekday ? String(t.due_weekday) : '', due_day: t.due_day ? String(t.due_day) : '', grace_days: String(t.grace_days),
  }))
  const [startsOn, setStartsOn] = useState(agreement.starts_on)
  const [drafts, setDrafts] = useState<TermDraft[]>(original)
  const [reason, setReason] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)

  const setDraft = (i: number, patch: Partial<TermDraft>) => setDrafts(ds => ds.map((d, j) => (j === i ? { ...d, ...patch } : d)))

  const body = (): CorrectionInput => {
    const terms: NonNullable<CorrectionInput['terms']> = []
    drafts.forEach((d, i) => {
      const o = original[i]
      const t: NonNullable<CorrectionInput['terms']>[number] = { id: d.id }
      if (Number(d.amount) !== Number(o.amount)) t.amount = Number(d.amount)
      if (d.frequency !== o.frequency) t.frequency = d.frequency
      const wd = d.frequency === 'weekly' ? d.due_weekday : ''
      if (wd !== o.due_weekday) t.due_weekday = wd ? Number(wd) : null
      const md = d.frequency === 'monthly' ? d.due_day : ''
      if (md !== o.due_day) t.due_day = md ? Number(md) : null
      if (Number(d.grace_days) !== Number(o.grace_days)) t.grace_days = Number(d.grace_days)
      if (Object.keys(t).length > 1) terms.push(t)
    })
    return {
      reason: reason.trim(),
      ...(startsOn !== agreement.starts_on ? { starts_on: startsOn } : {}),
      ...(terms.length ? { terms } : {}),
    }
  }

  const save = useMutation({
    mutationFn: () => rentApi.correctAgreement(agreement.id, body()),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['rent'] })
      toast.success('Correction saved.')
      onClose()
    },
    onError: err => {
      const fe = fieldErrorsOf(err)
      if (fe) { setErrors(fe); setError(fe.correction ?? null) } else setError(apiErrorMessage(err, 'Could not save the correction.'))
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)
    const errs: Record<string, string> = {}
    if (!reason.trim()) errs.reason = 'Say why this is being corrected.'
    drafts.forEach((d, i) => {
      if (!(Number(d.amount) > 0)) errs[`terms.${i}.amount`] = 'Enter a rent amount above 0.'
      if (d.frequency === 'weekly' && !d.due_weekday) errs[`terms.${i}.due_weekday`] = 'Choose the day rent is due.'
      if (d.frequency === 'monthly' && !d.due_day) errs[`terms.${i}.due_day`] = 'Choose the day of the month rent is due.'
    })
    setErrors(errs)
    if (Object.keys(errs).length === 0) save.mutate()
  }

  return (
    <Modal title="Correct rent" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <Field id="co-start" label="Rent started on" error={errors.starts_on}>
          <input id="co-start" type="date" value={startsOn} max={agreement.ends_on ?? today} onChange={e => setStartsOn(e.target.value)} className={inputClass} />
        </Field>
        {drafts.map((d, i) => (
          <fieldset key={d.id} className="space-y-3 rounded-xl border border-warm-200 p-3">
            <legend className="px-1 text-xs font-medium text-gray-500">Rent from {i === 0 ? 'the start' : d.effective_from}</legend>
            <div className="grid grid-cols-2 gap-3">
              <Field id={`co-${i}-amount`} label="Amount (TZS)" error={errors[`terms.${i}.amount`]}>
                <input id={`co-${i}-amount`} type="number" min="0" step="1" value={d.amount} onChange={e => setDraft(i, { amount: e.target.value })} className={inputClass} />
              </Field>
              <Field id={`co-${i}-frequency`} label="Paid" error={errors[`terms.${i}.frequency`]}>
                <select id={`co-${i}-frequency`} value={d.frequency} onChange={e => setDraft(i, { frequency: e.target.value as RentFrequency })} className={inputClass}>
                  <option value="weekly">Weekly</option>
                  <option value="daily">Daily</option>
                  <option value="monthly">Monthly</option>
                </select>
              </Field>
              {d.frequency === 'weekly' && (
                <Field id={`co-${i}-weekday`} label="Due day" error={errors[`terms.${i}.due_weekday`]}>
                  <select id={`co-${i}-weekday`} value={d.due_weekday} onChange={e => setDraft(i, { due_weekday: e.target.value })} className={inputClass}>
                    <option value="">Select…</option>
                    {WEEKDAYS.map(w => <option key={w.value} value={w.value}>{w.long}</option>)}
                  </select>
                </Field>
              )}
              {d.frequency === 'monthly' && (
                <Field id={`co-${i}-monthday`} label="Due day of month" error={errors[`terms.${i}.due_day`]}>
                  <select id={`co-${i}-monthday`} value={d.due_day} onChange={e => setDraft(i, { due_day: e.target.value })} className={inputClass}>
                    <option value="">Select…</option>
                    {MONTH_DAYS.map(m => <option key={m.value} value={m.value}>{m.label}</option>)}
                  </select>
                </Field>
              )}
              <Field id={`co-${i}-grace`} label="Grace days" error={errors[`terms.${i}.grace_days`]}>
                <input id={`co-${i}-grace`} type="number" min="0" max="30" step="1" value={d.grace_days} onChange={e => setDraft(i, { grace_days: e.target.value })} className={inputClass} />
              </Field>
            </div>
          </fieldset>
        ))}
        <Field id="co-reason" label="Reason" error={errors.reason}>
          <textarea id="co-reason" rows={2} maxLength={500} value={reason} onChange={e => setReason(e.target.value)} className={inputClass} />
        </Field>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>Save correction</button>
        </div>
      </form>
    </Modal>
  )
}
