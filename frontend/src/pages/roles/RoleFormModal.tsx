import { useMemo, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import {
  BASE_ROLE_LABEL, INERT_FOR_ADMIN, rolesApi,
  type BusinessRole, type PermissionCatalogue, type PermissionDef,
} from '@/api/roles'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { useEntitlements } from '@/hooks/useEntitlements'
import type { BaseRole } from '@/types'

/** The keys the form shows for a base: allowed for it, minus the ones that never work for the admin base. */
export function visiblePermissions(catalogue: PermissionCatalogue, base: BaseRole): PermissionDef[] {
  return catalogue.permissions.filter(
    (p) => p.allowed_bases.includes(base) && !(base === 'admin' && INERT_FOR_ADMIN.includes(p.key)),
  )
}

interface Props {
  catalogue: PermissionCatalogue
  /** null = create a new role. */
  role: BusinessRole | null
  onClose: () => void
}

export default function RoleFormModal({ catalogue, role, onClose }: Props) {
  const qc = useQueryClient()
  // A vehicle business has no shop data to scope: every role is built on the Administrator base.
  const vehicle = useEntitlements().businessType === 'vehicle'
  const bases = (vehicle ? ['admin'] : Object.keys(BASE_ROLE_LABEL)) as BaseRole[]
  const readOnly = role?.locked === true
  const builtin = role?.is_builtin === true
  const [name, setName] = useState(role?.name ?? '')
  const [base, setBase] = useState<BaseRole>(role?.base_role ?? (vehicle ? 'admin' : 'seller'))
  const [selected, setSelected] = useState<Set<string>>(() => new Set(role?.permissions ?? []))
  const [error, setError] = useState<string | null>(null)

  const visible = useMemo(() => visiblePermissions(catalogue, base), [catalogue, base])
  const fixed = useMemo(
    () => new Set(catalogue.base_roles.find((b) => b.key === base)?.fixed ?? []),
    [catalogue, base],
  )
  const grouped = useMemo(() => {
    const out: { group: string; items: PermissionDef[] }[] = []
    for (const group of catalogue.groups) {
      const items = visible.filter((p) => p.group === group)
      if (items.length > 0) out.push({ group, items })
    }
    return out
  }, [catalogue.groups, visible])

  const toggle = (key: string) => {
    setSelected((prev) => {
      const next = new Set(prev)
      if (next.has(key)) next.delete(key)
      else next.add(key)
      return next
    })
  }

  const mutation = useMutation({
    mutationFn: () => {
      // Only the editable keys of this base are sent; the server adds the base's fixed keys.
      const permissions = visible.filter((p) => !p.fixed_by_base && selected.has(p.key)).map((p) => p.key)
      if (!role) return rolesApi.create({ name: name.trim(), base_role: base, permissions })
      if (builtin) return rolesApi.update(role.id, { permissions })
      return rolesApi.update(role.id, { name: name.trim(), permissions })
    },
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['roles'] })
      void qc.invalidateQueries({ queryKey: ['me'] })
      toast.success(role ? 'Role saved.' : 'Role created.')
      onClose()
    },
    onError: (err) => setError(apiErrorMessage(err, 'Could not save the role.')),
  })

  const title = !role ? 'New role' : readOnly ? role.name : `Edit ${role.name}`

  return (
    <Modal title={title} onClose={onClose}>
      <form
        onSubmit={(e) => { e.preventDefault(); setError(null); mutation.mutate() }}
        className="space-y-4"
      >
        {readOnly && (
          <p className="rounded-lg bg-warm-50 px-3 py-2 text-xs text-gray-600">
            The Administrator role always has every permission and cannot be changed.
          </p>
        )}
        <Field id="role-name" label="Name">
          <input
            id="role-name"
            value={name}
            onChange={(e) => setName(e.target.value)}
            disabled={readOnly || builtin}
            maxLength={60}
            required
            className={inputClass}
          />
        </Field>
        <Field id="role-base" label="Base role">
          <select
            id="role-base"
            value={base}
            onChange={(e) => setBase(e.target.value as BaseRole)}
            disabled={role !== null || vehicle}
            className={inputClass}
          >
            {bases.map((b) => (
              <option key={b} value={b}>{BASE_ROLE_LABEL[b]}</option>
            ))}
          </select>
          {role === null && !vehicle && (
            <p className="text-xs text-gray-500">The base role decides which shop data the role sees. It cannot be changed later.</p>
          )}
        </Field>

        <div className="space-y-3">
          {grouped.map(({ group, items }) => (
            <fieldset key={group} className="rounded-xl border border-warm-100 p-3">
              <legend className="px-1 text-xs font-semibold uppercase tracking-wide text-gray-500">{group}</legend>
              <div className="space-y-1.5">
                {items.map((p) => {
                  const isFixed = p.fixed_by_base
                  const checked = readOnly || (isFixed ? fixed.has(p.key) : selected.has(p.key))
                  return (
                    <label key={p.key} className="flex items-center gap-2 text-sm text-gray-700">
                      <input
                        type="checkbox"
                        checked={checked}
                        disabled={readOnly || isFixed}
                        onChange={() => toggle(p.key)}
                        className="h-4 w-4 rounded border-gray-300 text-primary-600"
                      />
                      <span>{p.label}</span>
                      {isFixed && <span className="text-xs text-gray-400">Set by base role</span>}
                    </label>
                  )
                })}
              </div>
            </fieldset>
          ))}
        </div>

        {error && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}

        <div className="flex justify-end gap-3 pt-1">
          <button type="button" onClick={onClose} className={secondaryButton}>{readOnly ? 'Close' : 'Cancel'}</button>
          {!readOnly && (
            <button type="submit" disabled={mutation.isPending || name.trim() === ''} className={primaryButton}>
              {mutation.isPending ? 'Saving…' : role ? 'Save role' : 'Create role'}
            </button>
          )}
        </div>
      </form>
    </Modal>
  )
}
