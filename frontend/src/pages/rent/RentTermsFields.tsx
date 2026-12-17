import { Field, inputClass } from '@/components/platform/platformUi'
import { MONTH_DAYS, WEEKDAYS, fmtMoney, type AgreementKind, type RentFrequency, type RentTermsInput } from '@/api/rent'

/** Form state of rent terms: strings, as the inputs hold them. */
export interface RentTermsValue {
  frequency: RentFrequency
  amount: string
  due_weekday: string
  /** Monthly: day of the month (1-31). */
  due_day: string
  grace_days: string
  deposit_amount: string
  /** Rent-to-own (only where an agreement is created): the contract amounts. */
  kind: AgreementKind
  contract_total: string
  purchase_deposit: string
  cash_value: string
}

export const EMPTY_RENT_TERMS: RentTermsValue = {
  frequency: 'weekly', amount: '', due_weekday: '6', due_day: '1', grace_days: '0', deposit_amount: '',
  kind: 'rent', contract_total: '', purchase_deposit: '', cash_value: '',
}

/** Client-side checks matching the backend rules; keys match the API fields. */
export function validateRentTerms(v: RentTermsValue, withDeposit = true): Record<string, string> {
  const e: Record<string, string> = {}
  const amount = Number(v.amount)
  if (v.amount.trim() === '' || !Number.isFinite(amount) || amount <= 0) e.amount = 'Enter a rent amount above 0.'
  if (v.frequency === 'weekly' && !v.due_weekday) e.due_weekday = 'Choose the day rent is due.'
  if (v.frequency === 'monthly' && !v.due_day) e.due_day = 'Choose the day of the month rent is due.'
  const grace = Number(v.grace_days || 0)
  if (!Number.isInteger(grace) || grace < 0 || grace > 30) e.grace_days = 'Grace days must be between 0 and 30.'
  if (withDeposit && v.deposit_amount.trim() !== '' && (!Number.isFinite(Number(v.deposit_amount)) || Number(v.deposit_amount) < 0)) {
    e.deposit_amount = 'The deposit cannot be negative.'
  }
  if (v.kind === 'rent_to_own') {
    const total = Number(v.contract_total)
    if (v.contract_total.trim() === '' || !Number.isFinite(total) || total <= 0) e.contract_total = 'Enter the contract total.'
    const down = v.purchase_deposit.trim() === '' ? 0 : Number(v.purchase_deposit)
    if (!Number.isFinite(down) || down < 0) e.purchase_deposit = 'The purchase deposit cannot be negative.'
    else if (total > 0 && down >= total) e.purchase_deposit = 'The purchase deposit must be less than the contract total.'
    if (v.cash_value.trim() !== '' && (!Number.isFinite(Number(v.cash_value)) || Number(v.cash_value) < 0)) e.cash_value = 'The cash value cannot be negative.'
  }
  return e
}

export function toRentTermsInput(v: RentTermsValue): RentTermsInput {
  return {
    frequency: v.frequency,
    amount: Number(v.amount),
    ...(v.frequency === 'weekly' ? { due_weekday: Number(v.due_weekday) } : {}),
    ...(v.frequency === 'monthly' ? { due_day: Number(v.due_day) } : {}),
    grace_days: Number(v.grace_days || 0),
    ...(v.kind === 'rent_to_own' ? {
      kind: 'rent_to_own' as const,
      contract_total: Number(v.contract_total),
      purchase_deposit: v.purchase_deposit.trim() === '' ? 0 : Number(v.purchase_deposit),
      cash_value: v.cash_value.trim() === '' ? null : Number(v.cash_value),
    } : {}),
  }
}

/** "Instalments: 2,400,000 − 200,000 = 2,200,000 at 10,000 / day ≈ 220 days", or null when incomplete. */
export function rentToOwnPlan(v: RentTermsValue): string | null {
  const total = Number(v.contract_total)
  const down = v.purchase_deposit.trim() === '' ? 0 : Number(v.purchase_deposit)
  const amount = Number(v.amount)
  if (!(total > 0) || !(amount > 0) || !(down >= 0) || down >= total) return null
  const instalments = total - down
  const n = Math.ceil(instalments / amount)
  const per = v.frequency === 'monthly' ? 'month' : v.frequency === 'weekly' ? 'week' : 'day'
  const unit = n === 1 ? per : `${per}s`
  const head = down > 0 ? `${fmtMoney(total)} − ${fmtMoney(down)} = ${fmtMoney(instalments)}` : fmtMoney(instalments)
  return `Instalments: ${head} at ${fmtMoney(amount)} / ${per} ≈ ${n} ${unit} (without pauses).`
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
  /** Offer rent-to-own (creating an agreement). */
  showKind?: boolean
}

/** Frequency, amount, due weekday (weekly) or day of the month (monthly), grace days and optionally the deposit. */
export default function RentTermsFields({ idPrefix, value, onChange, errors = {}, showDeposit = true, showKind = false }: Props) {
  const set = (patch: Partial<RentTermsValue>) => onChange({ ...value, ...patch })
  const id = (f: string) => `${idPrefix}-${f}`

  const plan = value.kind === 'rent_to_own' ? rentToOwnPlan(value) : null

  return (
    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
      {showKind && (
        <Field id={id('kind')} label="Agreement type" error={errors.kind}>
          <select id={id('kind')} value={value.kind} onChange={e => set({ kind: e.target.value as AgreementKind })} className={inputClass}>
            <option value="rent">Rent (the vehicle stays yours)</option>
            <option value="rent_to_own">Rent-to-own (the driver buys it)</option>
          </select>
        </Field>
      )}
      {showKind && value.kind === 'rent_to_own' && (
        <>
          <Field id={id('contract_total')} label="Contract total (TZS)" error={errors.contract_total}>
            <input id={id('contract_total')} type="number" min="0" step="1" inputMode="numeric" value={value.contract_total} onChange={e => set({ contract_total: e.target.value })} className={inputClass} />
          </Field>
          <Field id={id('purchase_deposit')} label="Purchase deposit (TZS, optional)" error={errors.purchase_deposit}>
            <input id={id('purchase_deposit')} type="number" min="0" step="1" value={value.purchase_deposit} onChange={e => set({ purchase_deposit: e.target.value })} className={inputClass} />
          </Field>
          <Field id={id('cash_value')} label="Cash value of the vehicle (TZS, optional)" error={errors.cash_value}>
            <input id={id('cash_value')} type="number" min="0" step="1" value={value.cash_value} onChange={e => set({ cash_value: e.target.value })} className={inputClass} />
          </Field>
        </>
      )}
      <Field id={id('frequency')} label={value.kind === 'rent_to_own' ? 'Instalments are paid' : 'Rent is paid'} error={errors.frequency}>
        <select id={id('frequency')} value={value.frequency} onChange={e => set({ frequency: e.target.value as RentFrequency })} className={inputClass}>
          <option value="weekly">Weekly</option>
          <option value="daily">Daily</option>
          <option value="monthly">Monthly</option>
        </select>
      </Field>
      <Field id={id('amount')} label={value.frequency === 'monthly' ? 'Rent amount per month (TZS)' : 'Rent amount (TZS)'} error={errors.amount}>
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
      {value.frequency === 'monthly' && (
        <Field id={id('due_day')} label="Due day of month" error={errors.due_day}>
          <select id={id('due_day')} value={value.due_day} onChange={e => set({ due_day: e.target.value })} className={inputClass}>
            <option value="">Select…</option>
            {MONTH_DAYS.map(d => <option key={d.value} value={d.value}>{d.label}</option>)}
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
      {showKind && value.kind === 'rent_to_own' && (
        <p className="sm:col-span-2 text-xs text-gray-600">
          {plan ?? 'The purchase deposit counts toward the total; the deposit above is a refundable security deposit.'}
        </p>
      )}
    </div>
  )
}
