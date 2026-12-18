import { useEffect, useMemo, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useFieldArray, useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod/v4'
import { ArrowLeft, Plus, Trash2 } from 'lucide-react'
import { toast } from 'sonner'
import {
  BILLING_CYCLES,
  BUSINESS_KINDS,
  BUSINESS_TYPES,
  PAYMENT_METHODS,
  platformApi,
  type BillingCycle,
  type CreateBusinessPayload,
  type PaymentMethod,
} from '@/api/platform'
import {
  Field,
  PAYMENT_METHOD_LABEL,
  apiErrorMessage,
  inputClass,
  primaryButton,
  secondaryButton,
  todayStr,
} from '@/components/platform/platformUi'

const optional = (v: string) => (v.trim() === '' ? null : v.trim())

const schema = z
  .object({
    business_type: z.enum(BUSINESS_TYPES),
    wholesale: z.boolean(),
    single_shop: z.boolean(),
    name: z.string().trim().min(1, 'Business name is required').max(150),
    industry: z.string().trim().min(1, 'Industry is required').max(50),
    contact_phone: z.string().trim().min(1, 'Phone is required').max(20),
    owner_name: z.string().trim().min(1, 'Owner name is required').max(150),
    contact_email: z.union([z.literal(''), z.email('Enter a valid email')]),
    address: z.string().max(255),
    tin: z.string().max(30),
    plan_id: z.string().min(1, 'Choose a plan'),
    start: z.enum(['trial', 'payment']),
    billing_cycle: z.enum(BILLING_CYCLES),
    period_start: z.string(),
    amount: z.string(),
    payment_method: z.union([z.literal(''), z.enum(PAYMENT_METHODS)]),
    payment_reference: z.string().max(100),
    paid_at: z.string(),
    admin_name: z.string().trim().min(1, 'Admin name is required').max(255),
    admin_email: z.email('Enter a valid email'),
    admin_phone: z.string().max(20),
    admin_password: z.string().min(8, 'Password must be at least 8 characters'),
    store_name: z.string().max(100),
    shops: z.array(z.object({ name: z.string().max(100) })),
  })
  .superRefine((v, ctx) => {
    if (v.start !== 'payment') return
    const amount = Number(v.amount)
    if (v.amount.trim() === '' || !Number.isFinite(amount) || amount < 0) {
      ctx.addIssue({ code: 'custom', path: ['amount'], message: 'Enter the amount paid' })
    }
    if (v.payment_method === '') ctx.addIssue({ code: 'custom', path: ['payment_method'], message: 'Choose a payment method' })
    if (v.paid_at === '') ctx.addIssue({ code: 'custom', path: ['paid_at'], message: 'Enter the payment date' })
  })
  .superRefine((v, ctx) => {
    // Store and shops exist for retail and stationery; a single-shop stationery business has no store.
    if (v.business_type === 'vehicle') return
    const singleShop = v.business_type === 'stationery' && v.single_shop
    if (!singleShop && v.store_name.trim() === '') ctx.addIssue({ code: 'custom', path: ['store_name'], message: 'Store name is required' })
    if (singleShop && v.shops.length > 1) ctx.addIssue({ code: 'custom', path: ['shops'], message: 'A single-shop business has exactly one shop' })
    if (v.shops.length < 1) ctx.addIssue({ code: 'custom', path: ['shops'], message: 'Add at least one shop' })
    v.shops.forEach((s, i) => {
      if (s.name.trim() === '') ctx.addIssue({ code: 'custom', path: ['shops', i, 'name'], message: 'Shop name is required' })
    })
    const seen = new Set<string>()
    v.shops.forEach((s, i) => {
      const key = s.name.trim().toLowerCase()
      if (key && seen.has(key)) ctx.addIssue({ code: 'custom', path: ['shops', i, 'name'], message: 'Shop names must be different' })
      seen.add(key)
    })
  })

type FormValues = z.infer<typeof schema>

function toPayload(v: FormValues): CreateBusinessPayload {
  const payload: CreateBusinessPayload = {
    business_type: v.business_type,
    name: v.name.trim(),
    industry: v.industry.trim(),
    contact_phone: v.contact_phone.trim(),
    owner_name: v.owner_name.trim(),
    contact_email: optional(v.contact_email),
    address: optional(v.address),
    tin: optional(v.tin),
    plan_id: Number(v.plan_id),
    start: v.start,
    admin: { name: v.admin_name.trim(), email: v.admin_email.trim(), phone: optional(v.admin_phone), password: v.admin_password },
  }
  if (v.business_type === 'retail') {
    payload.store_name = v.store_name.trim()
    payload.shops = v.shops.map((s) => s.name.trim())
    payload.wholesale = v.wholesale
  }
  if (v.business_type === 'stationery') {
    payload.shops = v.shops.map((s) => s.name.trim())
    payload.single_shop = v.single_shop
    if (!v.single_shop) payload.store_name = v.store_name.trim()
  }
  if (v.start === 'payment') {
    payload.payment = {
      billing_cycle: v.billing_cycle,
      period_start: optional(v.period_start),
      amount: Number(v.amount),
      payment_method: v.payment_method as PaymentMethod,
      payment_reference: optional(v.payment_reference),
      paid_at: v.paid_at,
    }
  }
  return payload
}

function Section({ title, children }: { title: string; children: React.ReactNode }) {
  return (
    <section className="space-y-4 rounded-2xl border border-warm-200 bg-white p-5">
      <h2 className="text-sm font-semibold uppercase tracking-wide text-gray-500">{title}</h2>
      {children}
    </section>
  )
}

export default function NewBusinessPage() {
  const navigate = useNavigate()
  const qc = useQueryClient()
  const [serverError, setServerError] = useState<string | null>(null)

  const plans = useQuery({
    queryKey: ['platform', 'plans'],
    queryFn: () => platformApi.plans().then((r) => r.data.data),
  })

  const { register, control, handleSubmit, watch, setValue, getValues, formState: { errors } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: {
      business_type: 'retail',
      wholesale: false,
      single_shop: false,
      name: '', industry: '', contact_phone: '', owner_name: '', contact_email: '', address: '', tin: '',
      plan_id: '', start: 'trial',
      billing_cycle: 'monthly', period_start: '', amount: '', payment_method: '', payment_reference: '', paid_at: todayStr(),
      admin_name: '', admin_email: '', admin_phone: '', admin_password: '',
      store_name: 'Main Store',
      shops: [{ name: '' }],
    },
  })
  const shops = useFieldArray({ control, name: 'shops' })
  const type = watch('business_type')
  const wholesale = watch('wholesale')
  const singleShop = type === 'stationery' && watch('single_shop')
  const activePlans = useMemo(() => (plans.data ?? []).filter((p) => p.is_active && (p.business_type ?? 'retail') === type), [plans.data, type])

  const start = watch('start')
  const planId = watch('plan_id')
  const cycle = watch('billing_cycle')

  // Default to the first plan of the chosen type; switching type clears a plan that no longer applies.
  useEffect(() => {
    const current = getValues('plan_id')
    if (current !== '' && !activePlans.some((p) => String(p.id) === current)) setValue('plan_id', '')
    if (getValues('plan_id') === '' && activePlans.length > 0) setValue('plan_id', String(activePlans[0].id))
  }, [activePlans, getValues, setValue])

  // The amount follows the chosen plan and cycle; it stays editable.
  const plan = activePlans.find((p) => String(p.id) === planId)
  const price = plan ? (cycle === 'annual' ? plan.annual_price : plan.monthly_price) : undefined
  useEffect(() => {
    if (price !== undefined) setValue('amount', String(Number(price)))
  }, [price, setValue])

  const create = useMutation({
    mutationFn: (payload: CreateBusinessPayload) => platformApi.createBusiness(payload).then((r) => r.data),
    onSuccess: ({ data: { id }, warning }) => {
      qc.invalidateQueries({ queryKey: ['platform', 'businesses'] })
      toast.success('Business created.')
      if (warning) toast.warning(warning)
      navigate(`/platform/businesses/${id}`)
    },
    onError: (err) => setServerError(apiErrorMessage(err, 'Could not create the business.')),
  })

  const onSubmit = (values: FormValues) => {
    setServerError(null)
    create.mutate(toPayload(values))
  }

  return (
    <form onSubmit={handleSubmit(onSubmit)} noValidate className="mx-auto max-w-3xl space-y-5">
      <div className="flex items-center gap-3">
        <Link to="/platform/businesses" aria-label="Back to businesses" className="text-gray-500 hover:text-gray-700">
          <ArrowLeft size={18} />
        </Link>
        <h1 className="text-xl font-bold text-gray-900">New business</h1>
      </div>

      <Section title="Business type">
        <fieldset className="space-y-2">
          <legend className="text-sm font-medium text-gray-700">Business type</legend>
          {BUSINESS_KINDS.map((k) => (
            <label key={k.key} className="flex items-center gap-2 text-sm text-gray-700">
              <input
                type="radio"
                name="business_kind"
                value={k.key}
                checked={type === k.business_type && wholesale === k.wholesale}
                onChange={() => {
                  setValue('business_type', k.business_type)
                  setValue('wholesale', k.wholesale)
                }}
              /> {k.label}
            </label>
          ))}
          {type === 'stationery' && (
            <p className="text-xs text-gray-500">
              Sells products and services (photocopy, printing, binding…). Services take their materials from stock.
            </p>
          )}
          {type === 'retail' && (
            <p className="text-xs text-gray-500">
              {wholesale
                ? 'Products get a retail price, a wholesale price and a wholesale quantity threshold.'
                : 'Products get a retail price only.'}
            </p>
          )}
          <p className="text-xs text-gray-500">The type is fixed once the business is created.</p>
        </fieldset>
      </Section>

      <Section title="Details">
        <div className="grid gap-4 sm:grid-cols-2">
          <Field id="nb-name" label="Business name" error={errors.name?.message}>
            <input id="nb-name" {...register('name')} className={inputClass} />
          </Field>
          <Field id="nb-industry" label="Industry" error={errors.industry?.message}>
            <input id="nb-industry" {...register('industry')} placeholder="e.g. beauty" className={inputClass} />
          </Field>
          <Field id="nb-phone" label="Phone" error={errors.contact_phone?.message}>
            <input id="nb-phone" type="tel" {...register('contact_phone')} className={inputClass} />
          </Field>
          <Field id="nb-owner" label="Owner name" error={errors.owner_name?.message}>
            <input id="nb-owner" {...register('owner_name')} className={inputClass} />
          </Field>
          <Field id="nb-email" label="Email (optional)" error={errors.contact_email?.message}>
            <input id="nb-email" type="email" {...register('contact_email')} className={inputClass} />
          </Field>
          <Field id="nb-tin" label="TIN (optional)" error={errors.tin?.message}>
            <input id="nb-tin" {...register('tin')} className={inputClass} />
          </Field>
          <div className="sm:col-span-2">
            <Field id="nb-address" label="Address (optional)" error={errors.address?.message}>
              <input id="nb-address" {...register('address')} className={inputClass} />
            </Field>
          </div>
        </div>
      </Section>

      <Section title="Plan and start">
        <Field id="nb-plan" label="Plan" error={errors.plan_id?.message}>
          <select id="nb-plan" {...register('plan_id')} className={inputClass}>
            {activePlans.length === 0 && <option value="">{plans.isLoading ? 'Loading…' : 'No plans available'}</option>}
            {activePlans.map((p) => (
              <option key={p.id} value={p.id}>{p.name}</option>
            ))}
          </select>
        </Field>
        <fieldset className="space-y-2">
          <legend className="text-sm font-medium text-gray-700">Start</legend>
          <label className="flex items-center gap-2 text-sm text-gray-700">
            <input type="radio" value="trial" {...register('start')} /> 30-day free trial
          </label>
          <label className="flex items-center gap-2 text-sm text-gray-700">
            <input type="radio" value="payment" {...register('start')} /> Record first payment
          </label>
        </fieldset>
        {start === 'payment' && (
          <div className="grid gap-4 rounded-xl bg-warm-50 p-4 sm:grid-cols-2">
            <Field id="nb-cycle" label="Billing cycle">
              <select id="nb-cycle" {...register('billing_cycle')} className={inputClass}>
                {BILLING_CYCLES.map((c: BillingCycle) => (
                  <option key={c} value={c}>{c === 'annual' ? 'Annual' : 'Monthly'}</option>
                ))}
              </select>
            </Field>
            <Field id="nb-period-start" label="Period start (optional)">
              <input id="nb-period-start" type="date" {...register('period_start')} className={inputClass} />
            </Field>
            <Field id="nb-amount" label="Amount (TZS)" error={errors.amount?.message}>
              <input id="nb-amount" type="number" min={0} step="any" {...register('amount')} className={inputClass} />
            </Field>
            <Field id="nb-method" label="Payment method" error={errors.payment_method?.message}>
              <select id="nb-method" {...register('payment_method')} className={inputClass}>
                <option value="">Choose…</option>
                {PAYMENT_METHODS.map((m) => (
                  <option key={m} value={m}>{PAYMENT_METHOD_LABEL[m]}</option>
                ))}
              </select>
            </Field>
            <Field id="nb-ref" label="Reference (optional)" error={errors.payment_reference?.message}>
              <input id="nb-ref" {...register('payment_reference')} className={inputClass} />
            </Field>
            <Field id="nb-paid-at" label="Paid on" error={errors.paid_at?.message}>
              <input id="nb-paid-at" type="date" {...register('paid_at')} className={inputClass} />
            </Field>
          </div>
        )}
      </Section>

      <Section title="First administrator">
        <div className="grid gap-4 sm:grid-cols-2">
          <Field id="nb-admin-name" label="Admin name" error={errors.admin_name?.message}>
            <input id="nb-admin-name" {...register('admin_name')} className={inputClass} />
          </Field>
          <Field id="nb-admin-email" label="Admin email" error={errors.admin_email?.message}>
            <input id="nb-admin-email" type="email" {...register('admin_email')} className={inputClass} />
          </Field>
          <Field id="nb-admin-phone" label="Admin phone (optional)" error={errors.admin_phone?.message}>
            <input id="nb-admin-phone" type="tel" {...register('admin_phone')} className={inputClass} />
          </Field>
          <Field id="nb-admin-password" label="Password" error={errors.admin_password?.message}>
            <input id="nb-admin-password" type="password" autoComplete="new-password" {...register('admin_password')} className={inputClass} />
          </Field>
        </div>
      </Section>

      {type !== 'vehicle' && (
      <Section title={singleShop ? 'Shop' : 'Store and shops'}>
        {type === 'stationery' && (
          <label className="flex items-start gap-2 text-sm text-gray-700">
            <input
              type="checkbox"
              className="mt-0.5"
              checked={singleShop}
              onChange={(e) => {
                setValue('single_shop', e.target.checked)
                // One shop only: keep the first.
                if (e.target.checked && shops.fields.length > 1) shops.replace([getValues('shops')[0]])
              }}
            />
            <span>
              Single shop — buy directly into the shop
              <span className="block text-xs text-gray-500">No central store or distribution, and no second shop can be added.</span>
            </span>
          </label>
        )}
        {!singleShop && (
          <Field id="nb-store" label="Central store name" error={errors.store_name?.message}>
            <input id="nb-store" {...register('store_name')} className={inputClass} />
          </Field>
        )}
        <div className="space-y-3">
          {shops.fields.map((f, i) => (
            <div key={f.id} className="flex items-end gap-2">
              <div className="flex-1">
                <Field id={`nb-shop-${i}`} label={`Shop ${i + 1} name`} error={errors.shops?.[i]?.name?.message}>
                  <input id={`nb-shop-${i}`} {...register(`shops.${i}.name`)} className={inputClass} />
                </Field>
              </div>
              <button
                type="button"
                onClick={() => shops.remove(i)}
                disabled={shops.fields.length <= 1}
                aria-label={`Remove shop ${i + 1}`}
                className="mb-0.5 flex h-10 w-10 items-center justify-center rounded-lg border border-warm-200 text-gray-500 hover:bg-warm-100 disabled:opacity-40"
              >
                <Trash2 size={16} />
              </button>
            </div>
          ))}
          {errors.shops?.message && <p className="text-xs text-red-600">{errors.shops.message}</p>}
          {!singleShop && (
            <button type="button" onClick={() => shops.append({ name: '' })} className={`${secondaryButton} flex items-center gap-1.5`}>
              <Plus size={16} /> Add shop
            </button>
          )}
        </div>
      </Section>
      )}

      {serverError && <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{serverError}</p>}

      <div className="flex justify-end gap-2">
        <Link to="/platform/businesses" className={`${secondaryButton} inline-flex items-center`}>Cancel</Link>
        <button type="submit" disabled={create.isPending} className={primaryButton}>
          {create.isPending ? 'Creating…' : 'Create business'}
        </button>
      </div>
    </form>
  )
}
