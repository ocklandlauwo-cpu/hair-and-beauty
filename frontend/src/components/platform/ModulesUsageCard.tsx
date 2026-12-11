import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { platformApi, BUSINESS_MODULES, type PlatformBusinessDetail } from '@/api/platform'
import { apiErrorMessage, primaryButton } from './platformUi'
import { useInvalidateBusiness } from './useEntryMutation'

const USAGE: { key: 'shops' | 'users' | 'products'; label: string }[] = [
  { key: 'shops', label: 'Shops' },
  { key: 'users', label: 'Users' },
  { key: 'products', label: 'Products' },
]

interface Props {
  businessId: number
  modules: string[]
  limits: PlatformBusinessDetail['limits']
}

export default function ModulesUsageCard({ businessId, modules, limits }: Props) {
  const invalidate = useInvalidateBusiness(businessId)
  const [ticked, setTicked] = useState<string[]>(modules)

  const save = useMutation({
    mutationFn: () => platformApi.setModules(businessId, BUSINESS_MODULES.map((m) => m.key).filter((k) => ticked.includes(k))),
    onSuccess: () => { invalidate(); toast.success('Modules saved.') },
    onError: (err) => toast.error(apiErrorMessage(err, 'Could not save the modules.')),
  })

  const toggle = (key: string) => setTicked((t) => (t.includes(key) ? t.filter((k) => k !== key) : [...t, key]))

  return (
    <div className="grid gap-5 sm:grid-cols-2">
      <section className="space-y-3 rounded-2xl border border-warm-200 bg-white p-5">
        <h2 className="text-sm font-semibold uppercase tracking-wide text-gray-500">Modules</h2>
        <div className="space-y-2">
          {BUSINESS_MODULES.map((m) => (
            <label key={m.key} className="flex items-center gap-2 text-sm text-gray-800">
              <input type="checkbox" checked={ticked.includes(m.key)} onChange={() => toggle(m.key)} />
              {m.label}
            </label>
          ))}
        </div>
        <button type="button" disabled={save.isPending} onClick={() => save.mutate()} className={primaryButton}>Save modules</button>
      </section>

      <section className="space-y-3 rounded-2xl border border-warm-200 bg-white p-5">
        <h2 className="text-sm font-semibold uppercase tracking-wide text-gray-500">Usage</h2>
        <ul className="space-y-2 text-sm text-gray-800">
          {USAGE.map((u) => (
            <li key={u.key}>{`${u.label} ${limits[u.key]?.used ?? 0} of ${limits[u.key]?.max ?? 'unlimited'}`}</li>
          ))}
        </ul>
      </section>
    </div>
  )
}
