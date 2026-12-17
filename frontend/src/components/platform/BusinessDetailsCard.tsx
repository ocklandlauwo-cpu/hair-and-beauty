import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod/v4'
import { toast } from 'sonner'
import { platformApi, type PlatformBusinessDetail } from '@/api/platform'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from './platformUi'
import { useInvalidateBusiness } from './useEntryMutation'

/** Editable business details (shared with the Edit business dialog on the list). */
export const businessDetailsSchema = z.object({
  name: z.string().trim().min(1, 'Business name is required').max(150),
  industry: z.string().trim().min(1, 'Industry is required').max(50),
  contact_phone: z.string().trim().min(1, 'Phone is required').max(20),
  owner_name: z.string().trim().min(1, 'Owner name is required').max(150),
  contact_email: z.union([z.literal(''), z.email('Enter a valid email')]),
  address: z.string().max(255),
  tin: z.string().max(30),
})
export type BusinessDetailsValues = z.infer<typeof businessDetailsSchema>
type FormValues = BusinessDetailsValues

export const orNull = (v: string) => (v.trim() === '' ? null : v.trim())

function ActiveToggle({ business }: { business: PlatformBusinessDetail }) {
  const invalidate = useInvalidateBusiness(business.id)
  const [confirming, setConfirming] = useState(false)
  const next = !business.is_active
  const verb = next ? 'Activate' : 'Deactivate'

  const toggle = useMutation({
    mutationFn: () => platformApi.setBusinessActive(business.id, next),
    onSuccess: () => {
      invalidate()
      toast.success(next ? 'Business activated.' : 'Business deactivated.')
      setConfirming(false)
    },
    onError: (err) => toast.error(apiErrorMessage(err, 'Could not change the business status.')),
  })

  return (
    <>
      <button
        type="button"
        onClick={() => setConfirming(true)}
        className={next ? primaryButton : 'rounded-xl border border-red-200 bg-white px-4 h-10 text-sm font-semibold text-red-700 hover:bg-red-50'}
      >
        {verb}
      </button>
      {confirming && (
        <Modal title={`${verb} business`} onClose={() => setConfirming(false)}>
          <p className="mb-5 text-sm text-gray-600">
            {next
              ? `${business.name} and its users will be able to sign in again.`
              : `Everyone at ${business.name} is signed out on their next request and cannot sign in until it is reactivated.`}
          </p>
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setConfirming(false)} className={secondaryButton}>Cancel</button>
            <button
              type="button"
              disabled={toggle.isPending}
              onClick={() => toggle.mutate()}
              className={next ? primaryButton : 'rounded-xl bg-red-600 px-4 h-10 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50'}
            >
              {verb}
            </button>
          </div>
        </Modal>
      )}
    </>
  )
}

export default function BusinessDetailsCard({ business }: { business: PlatformBusinessDetail }) {
  const invalidate = useInvalidateBusiness(business.id)
  const [serverError, setServerError] = useState<string | null>(null)
  const { register, handleSubmit, formState: { errors, isDirty }, reset } = useForm<FormValues>({
    resolver: zodResolver(businessDetailsSchema),
    values: {
      name: business.name,
      industry: business.industry,
      contact_phone: business.phone ?? '',
      owner_name: business.owner_name ?? '',
      contact_email: business.email ?? '',
      address: business.address ?? '',
      tin: business.tin ?? '',
    },
    // A refetch (e.g. after a payment) must not wipe edits that haven't been saved.
    resetOptions: { keepDirtyValues: true },
  })

  const save = useMutation({
    mutationFn: (v: FormValues) => platformApi.updateBusiness(business.id, {
      name: v.name.trim(),
      industry: v.industry.trim(),
      contact_phone: v.contact_phone.trim(),
      owner_name: v.owner_name.trim(),
      contact_email: orNull(v.contact_email),
      address: orNull(v.address),
      tin: orNull(v.tin),
    }),
    onSuccess: () => { invalidate(); toast.success('Details saved.') },
    onError: (err) => setServerError(apiErrorMessage(err, 'Could not save the details.')),
  })

  return (
    <section className="space-y-4 rounded-2xl border border-warm-200 bg-white p-5">
      <div className="flex items-center justify-between gap-3">
        <h2 className="text-sm font-semibold uppercase tracking-wide text-gray-500">Details</h2>
        <ActiveToggle business={business} />
      </div>
      <form noValidate onSubmit={handleSubmit((v) => { setServerError(null); save.mutate(v) })} className="space-y-4">
        <div className="grid gap-4 sm:grid-cols-2">
          <Field id="bd-name" label="Business name" error={errors.name?.message}>
            <input id="bd-name" {...register('name')} className={inputClass} />
          </Field>
          <Field id="bd-industry" label="Industry" error={errors.industry?.message}>
            <input id="bd-industry" {...register('industry')} className={inputClass} />
          </Field>
          <Field id="bd-phone" label="Phone" error={errors.contact_phone?.message}>
            <input id="bd-phone" type="tel" {...register('contact_phone')} className={inputClass} />
          </Field>
          <Field id="bd-owner" label="Owner name" error={errors.owner_name?.message}>
            <input id="bd-owner" {...register('owner_name')} className={inputClass} />
          </Field>
          <Field id="bd-email" label="Email (optional)" error={errors.contact_email?.message}>
            <input id="bd-email" type="email" {...register('contact_email')} className={inputClass} />
          </Field>
          <Field id="bd-tin" label="TIN (optional)" error={errors.tin?.message}>
            <input id="bd-tin" {...register('tin')} className={inputClass} />
          </Field>
          <div className="sm:col-span-2">
            <Field id="bd-address" label="Address (optional)" error={errors.address?.message}>
              <input id="bd-address" {...register('address')} className={inputClass} />
            </Field>
          </div>
        </div>
        {serverError && <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{serverError}</p>}
        {isDirty && (
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => reset()} className={secondaryButton}>Discard</button>
            <button type="submit" disabled={save.isPending} className={primaryButton}>{save.isPending ? 'Saving…' : 'Save details'}</button>
          </div>
        )}
      </form>
    </section>
  )
}
