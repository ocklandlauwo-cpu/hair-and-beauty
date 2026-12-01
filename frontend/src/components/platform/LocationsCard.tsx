import { useState } from 'react'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { platformApi, type PlatformLocation } from '@/api/platform'
import Badge from '@/components/ui/Badge'
import { apiErrorMessage, inputClass, primaryButton, secondaryButton } from './platformUi'
import { useInvalidateBusiness } from './useEntryMutation'

function LocationRow({ businessId, location }: { businessId: number; location: PlatformLocation }) {
  const invalidate = useInvalidateBusiness(businessId)
  const [name, setName] = useState(location.name)

  const update = useMutation({
    mutationFn: (payload: { name?: string; is_active?: boolean }) => platformApi.updateLocation(businessId, location.id, payload),
    onSuccess: (res) => {
      invalidate(); toast.success('Saved.')
      if (res.data.warning) toast.warning(res.data.warning)
    },
    onError: (err) => toast.error(apiErrorMessage(err, 'Could not save.')),
  })

  const trimmed = name.trim()
  const renamed = trimmed !== '' && trimmed !== location.name

  return (
    <li className="flex flex-wrap items-center gap-2 py-2">
      <Badge variant={location.type === 'store' ? 'primary' : 'default'}>{location.type === 'store' ? 'Store' : 'Shop'}</Badge>
      <input
        aria-label={`Name of ${location.name}`}
        value={name}
        maxLength={100}
        onChange={(e) => setName(e.target.value)}
        className={`${inputClass} min-w-0 flex-1`}
      />
      {renamed && (
        <button type="button" disabled={update.isPending} onClick={() => update.mutate({ name: trimmed })} className={secondaryButton}>
          Rename
        </button>
      )}
      <button
        type="button"
        disabled={update.isPending}
        onClick={() => update.mutate({ is_active: !location.is_active })}
        aria-label={`${location.is_active ? 'Switch off' : 'Switch on'} ${location.name}`}
        className={secondaryButton}
      >
        {location.is_active ? 'Switch off' : 'Switch on'}
      </button>
      {!location.is_active && <Badge variant="danger">Off</Badge>}
    </li>
  )
}

export default function LocationsCard({ businessId, locations }: { businessId: number; locations: PlatformLocation[] }) {
  const invalidate = useInvalidateBusiness(businessId)
  const [name, setName] = useState('')
  const [type, setType] = useState<'shop' | 'store'>('shop')
  const [error, setError] = useState<string | null>(null)

  const create = useMutation({
    mutationFn: () => platformApi.createLocation(businessId, { name: name.trim(), type }),
    onSuccess: (res) => {
      invalidate(); setName(''); toast.success('Location added.')
      if (res.data.warning) toast.warning(res.data.warning)
    },
    onError: (err) => setError(apiErrorMessage(err, 'Could not add the location.')),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    if (!name.trim()) { setError('Name is required'); return }
    setError(null)
    create.mutate()
  }

  return (
    <section className="space-y-3 rounded-2xl border border-warm-200 bg-white p-5">
      <h2 className="text-sm font-semibold uppercase tracking-wide text-gray-500">Store and shops</h2>
      <ul className="divide-y divide-warm-100">
        {locations.map((l) => <LocationRow key={`${l.id}-${l.name}`} businessId={businessId} location={l} />)}
      </ul>
      <form onSubmit={submit} className="flex flex-wrap items-center gap-2 border-t border-warm-100 pt-3">
        <input aria-label="New location name" placeholder="New location name" value={name} maxLength={100} onChange={(e) => setName(e.target.value)} className={`${inputClass} min-w-0 flex-1`} />
        <select aria-label="New location type" value={type} onChange={(e) => setType(e.target.value as 'shop' | 'store')} className={`${inputClass} w-28`}>
          <option value="shop">Shop</option>
          <option value="store">Store</option>
        </select>
        <button type="submit" disabled={create.isPending} className={primaryButton}>Add</button>
        {error && <p role="alert" className="w-full text-xs text-red-600">{error}</p>}
      </form>
    </section>
  )
}
