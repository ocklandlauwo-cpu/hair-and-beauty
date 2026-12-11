import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { BUSINESS_TYPE_LABEL, PLAN_FEATURES, platformApi, type PlatformPlan } from '@/api/platform'
import { apiErrorMessage, inputClass, primaryButton } from './platformUi'

export const FEATURE_LABEL: Record<(typeof PLAN_FEATURES)[number], string> = {
  bank_cash: 'Bank & cash management',
  purchase_forecast: 'Stock purchase forecasting',
  branch_transfers: 'Transfers between branches',
  attendance: "Sellers' attendance",
  consolidated_dashboard: 'Consolidated branch dashboard',
  branch_comparison: 'Branch performance comparison',
  excel_pdf_reports: 'Excel & PDF reports',
  priority_support: 'Priority support',
  ai_reports: 'AI reports',
  asked_products: 'Most-asked products',
}

interface Draft {
  name: string
  monthly_price: string
  annual_price: string
  max_shops: string
  max_users: string
  max_products: string
  max_vehicles: string
  sms_per_month: string
  features: string[]
  is_active: boolean
}

type NumKey = 'monthly_price' | 'annual_price' | 'max_shops' | 'max_users' | 'max_products' | 'max_vehicles' | 'sms_per_month'

function toDraft(p: PlatformPlan): Draft {
  return {
    name: p.name,
    monthly_price: String(Number(p.monthly_price)),
    annual_price: String(Number(p.annual_price)),
    max_shops: String(p.max_shops),
    max_users: String(p.max_users),
    max_products: p.max_products === null ? '' : String(p.max_products),
    max_vehicles: p.max_vehicles == null ? '' : String(p.max_vehicles),
    sms_per_month: String(p.sms_per_month),
    features: [...p.features],
    is_active: p.is_active,
  }
}

export default function PlanCard({ plan }: { plan: PlatformPlan }) {
  const qc = useQueryClient()
  const [draft, setDraft] = useState<Draft>(() => toDraft(plan))
  const [saved, setSaved] = useState(false)
  const set = <K extends keyof Draft>(k: K, v: Draft[K]) => {
    setSaved(false)
    setDraft((d) => ({ ...d, [k]: v }))
  }

  const isVehicle = plan.business_type === 'vehicle'

  const save = useMutation({
    mutationFn: () => {
      const common = {
        name: draft.name.trim(),
        monthly_price: Number(draft.monthly_price),
        annual_price: Number(draft.annual_price),
        max_users: Number(draft.max_users),
        sms_per_month: Number(draft.sms_per_month),
        is_active: draft.is_active,
      }
      // A vehicle plan is limited by fleet size and has no shop/product limits or retail features;
      // the backend prohibits max_vehicles on a retail plan.
      return platformApi.updatePlan(plan.id, isVehicle
        ? { ...common, max_shops: plan.max_shops, max_vehicles: Number(draft.max_vehicles), features: [] }
        : {
            ...common,
            max_shops: Number(draft.max_shops),
            max_products: draft.max_products.trim() === '' ? null : Number(draft.max_products),
            features: PLAN_FEATURES.filter((f) => draft.features.includes(f)),
          })
    },
    onSuccess: (res) => {
      setDraft(toDraft(res.data.data))
      setSaved(true)
      qc.invalidateQueries({ queryKey: ['platform', 'plans'] })
    },
  })

  const num = (id: string, label: string, key: NumKey, placeholder?: string) => (
    <div className="space-y-1.5">
      <label htmlFor={`${id}-${plan.id}`} className="block text-sm font-medium text-gray-700">{label}</label>
      <input
        id={`${id}-${plan.id}`}
        type="number"
        min={0}
        value={draft[key]}
        placeholder={placeholder}
        onChange={(e) => set(key, e.target.value)}
        className={inputClass}
      />
    </div>
  )

  return (
    <fieldset
      aria-label={`${plan.name} plan`}
      className="space-y-4 rounded-2xl border border-warm-200 bg-white p-4 sm:p-5"
    >
      <div className="flex items-center justify-between gap-3">
        <p className="text-xs font-semibold uppercase tracking-wide text-gray-500">
          {plan.code}
          <span className="ml-2 rounded-full bg-warm-100 px-2 py-0.5 normal-case tracking-normal text-gray-700">{BUSINESS_TYPE_LABEL[plan.business_type ?? 'retail']}</span>
        </p>
        <label className="flex items-center gap-2 text-sm text-gray-700">
          <input type="checkbox" checked={draft.is_active} onChange={(e) => set('is_active', e.target.checked)} />
          Active
        </label>
      </div>

      <div className="space-y-1.5">
        <label htmlFor={`name-${plan.id}`} className="block text-sm font-medium text-gray-700">Name</label>
        <input id={`name-${plan.id}`} value={draft.name} onChange={(e) => set('name', e.target.value)} className={inputClass} />
      </div>

      <div className="grid grid-cols-2 gap-3">
        {num('monthly', 'Monthly price (TZS)', 'monthly_price')}
        {num('annual', 'Annual price (TZS)', 'annual_price')}
        {isVehicle ? num('vehicles', 'Max vehicles', 'max_vehicles') : num('shops', 'Max shops', 'max_shops')}
        {num('users', 'Max users', 'max_users')}
        {!isVehicle && num('products', 'Max products', 'max_products', 'Unlimited')}
        {num('sms', 'SMS per month', 'sms_per_month')}
      </div>

      {!isVehicle && (
      <div className="space-y-2">
        <p className="text-sm font-medium text-gray-700">Features</p>
        {PLAN_FEATURES.map((f) => (
          <label key={f} className="flex items-center gap-2 text-sm text-gray-700">
            <input
              type="checkbox"
              checked={draft.features.includes(f)}
              onChange={(e) => set('features', e.target.checked ? [...draft.features, f] : draft.features.filter((x) => x !== f))}
            />
            {FEATURE_LABEL[f]}
          </label>
        ))}
      </div>
      )}

      {save.isError && (
        <p role="alert" className="text-sm text-red-600">{apiErrorMessage(save.error, 'Could not save the plan.')}</p>
      )}
      {saved && <p role="status" className="text-sm text-green-700">Saved.</p>}
      <button type="button" onClick={() => save.mutate()} disabled={save.isPending} className={primaryButton}>
        {save.isPending ? 'Saving…' : 'Save plan'}
      </button>
    </fieldset>
  )
}
