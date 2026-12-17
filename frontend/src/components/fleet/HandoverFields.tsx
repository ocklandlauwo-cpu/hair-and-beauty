import { Field, inputClass } from '@/components/platform/platformUi'

/** FR-05: odometer reading and condition at handover (start) or return (end). Both optional. */
export default function HandoverFields({ idPrefix, when, mileage, condition, onMileage, onCondition, errors = {}, minMileage }: {
  idPrefix: string
  when: 'start' | 'end'
  mileage: string
  condition: string
  onMileage: (v: string) => void
  onCondition: (v: string) => void
  errors?: Record<string, string>
  /** The handover reading, when ending: the return reading cannot be lower. */
  minMileage?: number | null
}) {
  const label = when === 'start' ? 'at handover' : 'at return'
  return (
    <fieldset className="space-y-3 rounded-xl border border-warm-200 p-3">
      <legend className="px-1 text-sm font-semibold text-gray-900">{when === 'start' ? 'Handover (optional)' : 'Return (optional)'}</legend>
      <Field id={`${idPrefix}-mileage`} label={`Mileage ${label} (km)`} error={errors[`${when}_mileage`]}>
        <input
          id={`${idPrefix}-mileage`} type="number" min={0} step="1" inputMode="numeric"
          value={mileage} onChange={e => onMileage(e.target.value)} className={inputClass}
        />
      </Field>
      {minMileage != null && <p className="-mt-2 text-xs text-gray-500">Handover reading: {minMileage.toLocaleString('en-US')} km</p>}
      <Field id={`${idPrefix}-condition`} label={`Condition ${label}`} error={errors[`${when}_condition`]}>
        <textarea
          id={`${idPrefix}-condition`} rows={2} maxLength={1000} value={condition} onChange={e => onCondition(e.target.value)}
          placeholder="e.g. Good. Small scratch on the left mirror."
          className="block w-full rounded-lg border border-warm-200 px-3 py-2 text-sm"
        />
      </Field>
    </fieldset>
  )
}

/** "12,500 km · Good" style summary of a reading, or null when nothing was recorded. */
export function readingText(mileage: number | null | undefined, condition: string | null | undefined): string | null {
  const parts = [mileage != null ? `${mileage.toLocaleString('en-US')} km` : null, condition?.trim() || null].filter(Boolean)
  return parts.length ? parts.join(' · ') : null
}

/** The mileage input as the API wants it: a whole number, or null when empty. */
export function mileageValue(v: string): number | null {
  return v.trim() === '' ? null : Math.trunc(Number(v))
}
