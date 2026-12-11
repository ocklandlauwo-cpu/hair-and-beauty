import { useEffect, useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod/v4'
import { BILLING_CYCLES, PAYMENT_METHODS, platformApi, type BusinessType, type PaymentMethod } from '@/api/platform'
import { Field, Modal, PAYMENT_METHOD_LABEL, apiErrorMessage, inputClass, primaryButton, secondaryButton, todayStr } from './platformUi'
import { useEntryMutation } from './useEntryMutation'

const schema = z
  .object({
    plan_id: z.string().min(1, 'Choose a plan'),
    billing_cycle: z.enum(BILLING_CYCLES),
    period_start: z.string(),
    period_end: z.string(),
    amount: z.string().refine((v) => v.trim() !== '' && Number.isFinite(Number(v)) && Number(v) >= 0, 'Enter the amount'),
    payment_method: z.union([z.literal(''), z.enum(PAYMENT_METHODS)]),
    payment_reference: z.string().max(100),
    paid_at: z.string(),
  })
  .superRefine((v, ctx) => {
    if (Number(v.amount) > 0 && v.payment_method === '') ctx.addIssue({ code: 'custom', path: ['payment_method'], message: 'Choose a payment method' })
    if (Number(v.amount) > 0 && v.paid_at === '') ctx.addIssue({ code: 'custom', path: ['paid_at'], message: 'Enter the payment date' })
    if (v.period_end && !v.period_start) {
      ctx.addIssue({ code: 'custom', path: ['period_start'], message: 'Enter the period start too' })
    }
    if (v.period_start && v.period_end && v.period_end < v.period_start) {
      ctx.addIssue({ code: 'custom', path: ['period_end'], message: 'End must be on or after the start' })
    }
  })
type FormValues = z.infer<typeof schema>

const orNull = (v: string) => (v.trim() === '' ? null : v.trim())

interface Props {
  businessId: number
  currentPlanId: number | null
  /** Only plans of this type are offered (absent from an older backend: retail). */
  businessType?: BusinessType
  onClose: () => void
}

/** A subscription payment. Dates left blank are worked out by the server (a renewal follows the current end). */
export default function RecordPaymentDialog({ businessId, currentPlanId, businessType = 'retail', onClose }: Props) {
  const [serverError, setServerError] = useState<string | null>(null)
  const plansQuery = useQuery({
    queryKey: ['platform', 'plans'],
    queryFn: () => platformApi.plans().then((r) => r.data.data),
  })
  // Active plans, plus the business's current plan even if it has since been deactivated (a renewal).
  const plans = useMemo(
    () => (plansQuery.data ?? []).filter((p) => (p.business_type ?? 'retail') === businessType && (p.is_active || p.id === currentPlanId)),
    [plansQuery.data, currentPlanId, businessType],
  )

  const { register, handleSubmit, watch, setValue, getValues, formState: { errors } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: {
      plan_id: currentPlanId ? String(currentPlanId) : '',
      billing_cycle: 'monthly', period_start: '', period_end: '', amount: '',
      payment_method: '', payment_reference: '', paid_at: todayStr(),
    },
  })

  useEffect(() => {
    const chosen = getValues('plan_id')
    if (plans.length > 0 && !plans.some((p) => String(p.id) === chosen)) setValue('plan_id', String(plans[0].id))
  }, [plans, getValues, setValue])

  // The amount follows the chosen plan and cycle; it stays editable.
  const planId = watch('plan_id')
  const cycle = watch('billing_cycle')
  const plan = plans.find((p) => String(p.id) === planId)
  const price = plan ? (cycle === 'annual' ? plan.annual_price : plan.monthly_price) : undefined
  useEffect(() => {
    if (price !== undefined) setValue('amount', String(Number(price)))
  }, [price, setValue])

  const save = useEntryMutation(businessId, {
    success: 'Payment recorded.',
    onDone: onClose,
    onError: (err) => setServerError(apiErrorMessage(err, 'Could not record the payment.')),
  })

  const submit = (v: FormValues) => {
    setServerError(null)
    save.mutate({
      type: 'subscription',
      plan_id: Number(v.plan_id),
      billing_cycle: v.billing_cycle,
      period_start: orNull(v.period_start),
      period_end: orNull(v.period_end),
      amount: Number(v.amount),
      payment_method: v.payment_method === '' ? null : (v.payment_method as PaymentMethod),
      payment_reference: orNull(v.payment_reference),
      paid_at: orNull(v.paid_at),
    })
  }

  return (
    <Modal title="Record payment" onClose={onClose}>
      <form noValidate onSubmit={handleSubmit(submit)} className="space-y-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <Field id="rp-plan" label="Plan" error={errors.plan_id?.message}>
            <select id="rp-plan" {...register('plan_id')} className={inputClass}>
              {plans.length === 0 && <option value={currentPlanId ?? ''}>{plansQuery.isLoading ? 'Loading…' : 'No plans'}</option>}
              {plans.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
            </select>
          </Field>
          <Field id="rp-cycle" label="Billing cycle">
            <select id="rp-cycle" {...register('billing_cycle')} className={inputClass}>
              <option value="monthly">Monthly</option>
              <option value="annual">Annual</option>
            </select>
          </Field>
          <Field id="rp-start" label="Period start (optional)" error={errors.period_start?.message}>
            <input id="rp-start" type="date" {...register('period_start')} className={inputClass} />
          </Field>
          <Field id="rp-end" label="Period end (optional)" error={errors.period_end?.message}>
            <input id="rp-end" type="date" {...register('period_end')} className={inputClass} />
          </Field>
          <Field id="rp-amount" label="Amount (TZS)" error={errors.amount?.message}>
            <input id="rp-amount" type="number" min={0} step="any" {...register('amount')} className={inputClass} />
          </Field>
          <Field id="rp-method" label="Payment method" error={errors.payment_method?.message}>
            <select id="rp-method" {...register('payment_method')} className={inputClass}>
              <option value="">Choose…</option>
              {PAYMENT_METHODS.map((m) => <option key={m} value={m}>{PAYMENT_METHOD_LABEL[m]}</option>)}
            </select>
          </Field>
          <Field id="rp-ref" label="Reference (optional)" error={errors.payment_reference?.message}>
            <input id="rp-ref" {...register('payment_reference')} className={inputClass} />
          </Field>
          <Field id="rp-paid" label="Paid on" error={errors.paid_at?.message}>
            <input id="rp-paid" type="date" {...register('paid_at')} className={inputClass} />
          </Field>
        </div>
        {serverError && <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{serverError}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>{save.isPending ? 'Saving…' : 'Save'}</button>
        </div>
      </form>
    </Modal>
  )
}
