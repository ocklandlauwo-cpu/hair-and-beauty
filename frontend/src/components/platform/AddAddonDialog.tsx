import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod/v4'
import { ADDON_TYPES, PAYMENT_METHODS, type AddonType, type BusinessType, type PaymentMethod } from '@/api/platform'
import { Field, Modal, PAYMENT_METHOD_LABEL, apiErrorMessage, inputClass, primaryButton, secondaryButton, todayStr } from './platformUi'
import { useEntryMutation } from './useEntryMutation'

const ADDON_LABEL: Record<AddonType, string> = { branch: 'Extra shop', user: 'Extra user', sms: 'SMS' }

const schema = z
  .object({
    addon_type: z.enum(ADDON_TYPES),
    addon_quantity: z.string().regex(/^\d+$/, 'Enter a whole number').refine((v) => Number(v) >= 1, 'At least 1'),
    amount: z.string(),
    payment_method: z.union([z.literal(''), z.enum(PAYMENT_METHODS)]),
    payment_reference: z.string().max(100),
    paid_at: z.string(),
  })
  .superRefine((v, ctx) => {
    // SMS packs get their amount from the pack price; every other add-on needs one.
    if (v.addon_type !== 'sms' && !(v.amount.trim() !== '' && Number.isFinite(Number(v.amount)) && Number(v.amount) >= 0)) {
      ctx.addIssue({ code: 'custom', path: ['amount'], message: 'Enter the amount' })
    }
    const amount = v.addon_type === 'sms' ? 1 : Number(v.amount)
    if (amount > 0 && v.payment_method === '') ctx.addIssue({ code: 'custom', path: ['payment_method'], message: 'Choose a payment method' })
    if (amount > 0 && v.paid_at === '') ctx.addIssue({ code: 'custom', path: ['paid_at'], message: 'Enter the payment date' })
  })
type FormValues = z.infer<typeof schema>

/** An add-on raises a limit. It never extends access. */
export default function AddAddonDialog({ businessId, businessType = 'retail', smsPack, onClose }: {
  businessId: number
  businessType?: BusinessType
  /** SMS are sold only as whole packs at one price (SRS decision 5). */
  smsPack?: { size: number; price: number }
  onClose: () => void
}) {
  // A vehicle business has no shops, so the extra-shop add-on is not offered.
  const addonTypes = ADDON_TYPES.filter((t) => businessType !== 'vehicle' || t !== 'branch')
  const [serverError, setServerError] = useState<string | null>(null)
  const { register, handleSubmit, watch, formState: { errors } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { addon_type: businessType === 'vehicle' ? 'user' : 'branch', addon_quantity: '1', amount: '', payment_method: '', payment_reference: '', paid_at: todayStr() },
  })
  const save = useEntryMutation(businessId, {
    success: 'Add-on recorded.',
    onDone: onClose,
    onError: (err) => setServerError(apiErrorMessage(err, 'Could not record the add-on.')),
  })

  // SMS in packs: the quantity box counts packs, and the amount follows the pack price.
  const packs = watch('addon_type') === 'sms' && smsPack ? Math.max(0, Math.trunc(Number(watch('addon_quantity')) || 0)) : null
  const packAmount = packs !== null && smsPack ? packs * smsPack.price : null

  const submit = (v: FormValues) => {
    setServerError(null)
    const byPack = v.addon_type === 'sms' && smsPack
    save.mutate({
      type: 'addon',
      addon_type: v.addon_type,
      addon_quantity: byPack ? Number(v.addon_quantity) * smsPack.size : Number(v.addon_quantity),
      amount: byPack ? Number(v.addon_quantity) * smsPack.price : Number(v.amount),
      payment_method: v.payment_method === '' ? null : (v.payment_method as PaymentMethod),
      payment_reference: v.payment_reference.trim() || null,
      paid_at: v.paid_at || null,
    })
  }

  return (
    <Modal title="Add add-on" onClose={onClose}>
      <form noValidate onSubmit={handleSubmit(submit)} className="space-y-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <Field id="ao-type" label="Type">
            <select id="ao-type" {...register('addon_type')} className={inputClass}>
              {addonTypes.map((t) => <option key={t} value={t}>{ADDON_LABEL[t]}</option>)}
            </select>
          </Field>
          <Field id="ao-qty" label={packs !== null ? `Packs of ${smsPack!.size} SMS` : 'Quantity'} error={errors.addon_quantity?.message}>
            <input id="ao-qty" type="number" min={1} {...register('addon_quantity')} className={inputClass} />
          </Field>
          {packAmount !== null ? (
            <Field id="ao-amount-pack" label="Amount (TZS)">
              <input id="ao-amount-pack" readOnly value={packAmount.toLocaleString('en-US')} className={`${inputClass} bg-warm-50`} />
            </Field>
          ) : (
            <Field id="ao-amount" label="Amount (TZS)" error={errors.amount?.message}>
              <input id="ao-amount" type="number" min={0} step="any" {...register('amount')} className={inputClass} />
            </Field>
          )}
          {packs !== null && (
            <p className="text-xs text-gray-500 sm:col-span-2">
              {(packs * smsPack!.size).toLocaleString('en-US')} SMS at TZS {smsPack!.price.toLocaleString('en-US')} per {smsPack!.size}. The price is the same for every business.
            </p>
          )}
          <Field id="ao-method" label="Payment method" error={errors.payment_method?.message}>
            <select id="ao-method" {...register('payment_method')} className={inputClass}>
              <option value="">Choose…</option>
              {PAYMENT_METHODS.map((m) => <option key={m} value={m}>{PAYMENT_METHOD_LABEL[m]}</option>)}
            </select>
          </Field>
          <Field id="ao-ref" label="Reference (optional)" error={errors.payment_reference?.message}>
            <input id="ao-ref" {...register('payment_reference')} className={inputClass} />
          </Field>
          <Field id="ao-paid" label="Paid on" error={errors.paid_at?.message}>
            <input id="ao-paid" type="date" {...register('paid_at')} className={inputClass} />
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
