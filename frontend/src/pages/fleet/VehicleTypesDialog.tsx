import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { fleetApi, type VehicleType } from '@/api/fleet'
import { Modal, apiErrorMessage, inputClass, primaryButton } from '@/components/platform/platformUi'

export default function VehicleTypesDialog({ canManage, onClose }: { canManage: boolean; onClose: () => void }) {
  const qc = useQueryClient()
  const [name, setName] = useState('')
  const [editing, setEditing] = useState<{ id: number; name: string } | null>(null)
  const [error, setError] = useState<string | null>(null)

  const { data: types, isLoading } = useQuery({
    queryKey: ['vehicle-types'],
    queryFn: () => fleetApi.listVehicleTypes().then(r => r.data.data),
  })

  const done = (message: string) => {
    qc.invalidateQueries({ queryKey: ['vehicle-types'] })
    qc.invalidateQueries({ queryKey: ['vehicles'] })
    setError(null)
    toast.success(message)
  }
  const fail = (fallback: string) => (err: unknown) => setError(apiErrorMessage(err, fallback))

  const create = useMutation({
    mutationFn: () => fleetApi.createVehicleType({ name: name.trim() }),
    onSuccess: () => { setName(''); done('Vehicle type added.') },
    onError: fail('Could not add the vehicle type.'),
  })
  const update = useMutation({
    mutationFn: (v: { id: number; data: { name?: string; is_active?: boolean } }) => fleetApi.updateVehicleType(v.id, v.data),
    onSuccess: () => { setEditing(null); done('Vehicle type updated.') },
    onError: fail('Could not update the vehicle type.'),
  })
  const remove = useMutation({
    mutationFn: (id: number) => fleetApi.deleteVehicleType(id),
    onSuccess: () => done('Vehicle type deleted.'),
    onError: fail('Could not delete the vehicle type.'),
  })

  const row = (t: VehicleType) => (
    <li key={t.id} className="flex items-center gap-2 py-2 text-sm">
      {editing?.id === t.id ? (
        <>
          <input aria-label="Type name" value={editing.name} onChange={e => setEditing({ id: t.id, name: e.target.value })} className={inputClass} />
          <button type="button" onClick={() => update.mutate({ id: t.id, data: { name: editing.name.trim() } })} className="text-xs font-medium text-primary-700 hover:underline">Save</button>
          <button type="button" onClick={() => setEditing(null)} className="text-xs text-gray-500 hover:underline">Cancel</button>
        </>
      ) : (
        <>
          <span className={t.is_active ? 'flex-1 text-gray-900' : 'flex-1 text-gray-400 line-through'}>{t.name}</span>
          <span className="text-xs text-gray-500">{t.vehicles_count} vehicle{t.vehicles_count === 1 ? '' : 's'}</span>
          {canManage && (
            <>
              <button type="button" onClick={() => setEditing({ id: t.id, name: t.name })} className="text-xs font-medium text-primary-700 hover:underline">Rename</button>
              <button type="button" onClick={() => update.mutate({ id: t.id, data: { is_active: !t.is_active } })} className="text-xs font-medium text-gray-600 hover:underline">
                {t.is_active ? 'Deactivate' : 'Activate'}
              </button>
              {t.vehicles_count === 0 && (
                <button type="button" onClick={() => remove.mutate(t.id)} className="text-xs font-medium text-red-600 hover:underline">Delete</button>
              )}
            </>
          )}
        </>
      )}
    </li>
  )

  return (
    <Modal title="Vehicle types" onClose={onClose}>
      {isLoading ? <p className="text-sm text-gray-400">Loading…</p> : <ul className="divide-y divide-warm-100">{(types ?? []).map(row)}</ul>}
      {canManage && (
        <form className="mt-4 flex gap-2" onSubmit={e => { e.preventDefault(); if (name.trim()) create.mutate() }}>
          <input aria-label="New type name" placeholder="New vehicle type" value={name} onChange={e => setName(e.target.value)} className={inputClass} />
          <button type="submit" disabled={create.isPending || !name.trim()} className={primaryButton}>Add</button>
        </form>
      )}
      {error && <p role="alert" className="mt-3 text-sm text-red-600">{error}</p>}
    </Modal>
  )
}
