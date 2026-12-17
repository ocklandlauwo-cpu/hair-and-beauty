import { useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { toast } from 'sonner'
import { platformApi, type PlatformBusinessDetail } from '@/api/platform'
import { businessDetailsSchema, orNull, type BusinessDetailsValues } from './BusinessDetailsCard'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from './platformUi'
import { useInvalidateBusiness } from './useEntryMutation'

function EditForm({ business, onClose }: { business: PlatformBusinessDetail; onClose: () => void }) {
  const invalidate = useInvalidateBusiness(business.id)
  const [active, setActive] = useState(business.is_active)
  const [planId, setPlanId] = useState(business.plan ? String(business.plan.id) : '')
  const plans = useQuery({ queryKey: ['platform', 'plans'], queryFn: () => platformApi.plans().then((r) => r.data.data) })
  // Active plans of the business's own type; the current one stays listed even if switched off since.
  const planOptions = (plans.data ?? []).filter((p) =>
    (p.business_type ?? 'retail') === (business.business_type ?? 'retail') && (p.is_active || p.id === business.plan?.id))
  const planChanged = planId !== '' && planId !== String(business.plan?.id ?? '')
  const [serverError, setServerError] = useState<string | null>(null)
  const { register, handleSubmit, formState: { errors, isDirty } } = useForm<BusinessDetailsValues>({
    resolver: zodResolver(businessDetailsSchema),
    defaultValues: {
      name: business.name,
      industry: business.industry,
      contact_phone: business.phone ?? '',
      owner_name: business.owner_name ?? '',
      contact_email: business.email ?? '',
      address: business.address ?? '',
      tin: business.tin ?? '',
    },
  })
  const statusChanged = active !== business.is_active

  const save = useMutation({
    mutationFn: async (v: BusinessDetailsValues) => {
      // Details first: if they are refused, the status is left as it was.
      if (isDirty) {
        await platformApi.updateBusiness(business.id, {
          name: v.name.trim(),
          industry: v.industry.trim(),
          contact_phone: v.contact_phone.trim(),
          owner_name: v.owner_name.trim(),
          contact_email: orNull(v.contact_email),
          address: orNull(v.address),
          tin: orNull(v.tin),
        })
      }
      if (planChanged) await platformApi.setBusinessPlan(business.id, Number(planId))
      if (statusChanged) await platformApi.setBusinessActive(business.id, active)
    },
    onSuccess: () => {
      invalidate()
      toast.success(statusChanged ? (active ? 'Business saved and activated.' : 'Business saved and deactivated.') : planChanged ? 'Business saved; plan changed.' : 'Business saved.')
      onClose()
    },
    onError: (err) => { invalidate(); setServerError(apiErrorMessage(err, 'Could not save the business.')) },
  })

  return (
    <form noValidate onSubmit={handleSubmit((v) => { setServerError(null); save.mutate(v) })} className="space-y-4">
      <div className="grid gap-4 sm:grid-cols-2">
        <Field id="eb-name" label="Business name" error={errors.name?.message}>
          <input id="eb-name" {...register('name')} className={inputClass} />
        </Field>
        <Field id="eb-industry" label="Industry" error={errors.industry?.message}>
          <input id="eb-industry" {...register('industry')} className={inputClass} />
        </Field>
        <Field id="eb-phone" label="Phone" error={errors.contact_phone?.message}>
          <input id="eb-phone" type="tel" {...register('contact_phone')} className={inputClass} />
        </Field>
        <Field id="eb-owner" label="Owner name" error={errors.owner_name?.message}>
          <input id="eb-owner" {...register('owner_name')} className={inputClass} />
        </Field>
        <Field id="eb-email" label="Email (optional)" error={errors.contact_email?.message}>
          <input id="eb-email" type="email" {...register('contact_email')} className={inputClass} />
        </Field>
        <Field id="eb-tin" label="TIN (optional)" error={errors.tin?.message}>
          <input id="eb-tin" {...register('tin')} className={inputClass} />
        </Field>
        <div className="sm:col-span-2">
          <Field id="eb-address" label="Address (optional)" error={errors.address?.message}>
            <input id="eb-address" {...register('address')} className={inputClass} />
          </Field>
        </div>
      </div>

      <div>
        <Field id="eb-plan" label="Plan">
          <select id="eb-plan" value={planId} onChange={(e) => setPlanId(e.target.value)} className={inputClass} disabled={plans.isLoading}>
            {planId === '' && <option value="">{plans.isLoading ? 'Loading…' : 'Choose a plan'}</option>}
            {planOptions.map((p) => (
              <option key={p.id} value={p.id}>
                {p.name} — TZS {Number(p.monthly_price).toLocaleString('en-US')}/month{p.is_active ? '' : ' (switched off)'}
              </option>
            ))}
          </select>
        </Field>
        {planChanged && (
          <p role="note" className="mt-1 rounded-lg bg-blue-50 px-3 py-2 text-sm text-blue-800">
            The new plan's limits and features apply at once. Dates and payments do not change, and nothing is charged: record a payment for any price difference.
            Until the business's first payment, limits stay at the smallest plan's.
          </p>
        )}
      </div>

      <fieldset className="space-y-2">
        <legend className="text-sm font-medium text-gray-700">Status</legend>
        <div className="flex gap-4">
          <label className="flex items-center gap-2 text-sm text-gray-700">
            <input type="radio" name="eb-status" checked={active} onChange={() => setActive(true)} /> Active
          </label>
          <label className="flex items-center gap-2 text-sm text-gray-700">
            <input type="radio" name="eb-status" checked={!active} onChange={() => setActive(false)} /> Inactive
          </label>
        </div>
        {statusChanged && (
          <p role="note" className={`rounded-lg px-3 py-2 text-sm ${active ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800'}`}>
            {active
              ? `${business.name} and its users will be able to sign in again.`
              : `Everyone at ${business.name} is signed out on their next request and cannot sign in until it is reactivated.`}
          </p>
        )}
      </fieldset>

      {serverError && <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{serverError}</p>}
      <div className="flex justify-end gap-2">
        <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
        <button
          type="submit"
          disabled={save.isPending || (!isDirty && !statusChanged && !planChanged)}
          className={statusChanged && !active ? 'rounded-xl bg-red-600 px-4 h-10 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50' : primaryButton}
        >
          {save.isPending ? 'Saving…' : statusChanged && !active ? 'Save and deactivate' : 'Save'}
        </button>
      </div>
    </form>
  )
}

/** Super admin: edit a business's details and status (Active / Inactive) from the Businesses list. */
export default function EditBusinessDialog({ businessId, onClose }: { businessId: number; onClose: () => void }) {
  const detail = useQuery({
    queryKey: ['platform', 'business', businessId],
    queryFn: () => platformApi.business(businessId).then((r) => r.data.data),
  })

  return (
    <Modal title={detail.data ? `Edit ${detail.data.name}` : 'Edit business'} onClose={onClose}>
      {detail.isLoading && <p className="text-sm text-gray-500">Loading…</p>}
      {detail.isError && <p role="alert" className="text-sm text-red-600">Could not load the business.</p>}
      {detail.data && <EditForm business={detail.data} onClose={onClose} />}
    </Modal>
  )
}
