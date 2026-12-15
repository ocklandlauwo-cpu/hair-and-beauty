import { Field, inputClass } from '@/components/platform/platformUi'
import { WEEKDAYS, type RentFrequency, type RentTermsInput } from '@/api/rent'

/** Form state of rent terms: strings, as the inputs hold them. */
export interface RentTermsValue {
  frequency: RentFrequency
  amount: string
  due_weekday: string
  grace_days: string
  deposit_amount: string
}

export const EMPTY_RENT_TERMS: RentTermsValue = { frequency: 'weekly', amount: '', due_weekday: '6', grace_days: '0', deposit_amount: '' }

/** Client-side checks matching the backend rules; keys match the API fields. */
export function validateRentTerms(v: RentTermsValue, withDeposit = true): Record<string, string> {
  const e: Record<string, string> = {}
  const amount = Number(v.amount)
  if (v.amount.trim() === '' || !Number.isFinite(amount) || amount <= 0) e.amount = 'Enter a rent amount above 0.'
  if (v.frequency === 'weekly' && !v.due_weekday) e.due_weekday = 'Choose the day rent is due.'
  const grace = Number(v.grace_days || 0)
  if (!Number.isInteger(grace) || grace < 0 || grace > 30) e.grace_days = 'Grace days must be between 0 and 30.'
  if (withDeposit && v.deposit_amount.trim() !== '' && (!Number.isFinite(Number(v.deposit_amount)) || Number(v.deposit_amount) < 0)) {
    e.deposit_amount = 'The deposit cannot be negative.'
  }
  return e
}

export function toRentTermsInput(v: RentTermsValue): RentTermsInput {
  return {
    frequency: v.frequency,
    amount: Number(v.amount),
    ...(v.frequency === 'weekly' ? { due_weekday: Number(v.due_weekday) } : {}),
    grace_days: Number(v.grace_days || 0),
  }
}

export function depositOf(v: RentTermsValue): number {
  return v.deposit_amount.trim() === '' ? 0 : Number(v.deposit_amount)
}

interface Props {
  idPrefix: string
  value: RentTermsValue
  onChange: (v: RentTermsValue) => void
  errors?: Record<string, string>
  showDeposit?: boolean
}

/** Frequency, amount, due weekday (weekly only), grace days and optionally the deposit. */
export default function RentTermsFields({ idPrefix, value, onChange, errors = {}, showDeposit = true }: Props) {
  const set = (patch: Partial<RentTermsValue>) => onChange({ ...value, ...patch })
  const id = (f: string) => `${idPrefix}-${f}`

  return (
    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
      <Field id={id('frequency')} label="Rent is paid" error={errors.frequency}>
        <select id={id('frequency')} value={value.frequency} onChange={e => set({ frequency: e.target.value as RentFrequency })} className={inputClass}>
          <option value="weekly">Weekly</option>
          <option value="daily">Daily</option>
        </select>
      </Field>
      <Field id={id('amount')} label="Rent amount (TZS)" error={errors.amount}>
        <input id={id('amount')} type="number" min="0" step="1" inputMode="numeric" value={value.amount} onChange={e => set({ amount: e.target.value })} className={inputClass} />
      </Field>
      {value.frequency === 'weekly' && (
        <Field id={id('due_weekday')} label="Due day" error={errors.due_weekday}>
          <select id={id('due_weekday')} value={value.due_weekday} onChange={e => set({ due_weekday: e.target.value })} className={inputClass}>
            <option value="">Select…</option>
            {WEEKDAYS.map(w => <option key={w.value} value={w.value}>{w.long}</option>)}
          </select>
        </Field>
      )}
      <Field id={id('grace_days')} label="Grace days" error={errors.grace_days}>
        <input id={id('grace_days')} type="number" min="0" max="30" step="1" value={value.grace_days} onChange={e => set({ grace_days: e.target.value })} className={inputClass} />
      </Field>
      {showDeposit && (
        <Field id={id('deposit_amount')} label="Deposit (TZS)" error={errors.deposit_amount}>
          <input id={id('deposit_amount')} type="number" min="0" step="1" value={value.deposit_amount} onChange={e => set({ deposit_amount: e.target.value })} className={inputClass} />
        </Field>
      )}
    </div>
  )
}
