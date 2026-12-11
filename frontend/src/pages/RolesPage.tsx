import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Eye, Pencil, Plus, Trash2 } from 'lucide-react'
import { toast } from 'sonner'
import { BASE_ROLE_LABEL, rolesApi, type BusinessRole } from '@/api/roles'
import DataTable from '@/components/ui/DataTable'
import Badge from '@/components/ui/Badge'
import { apiErrorMessage } from '@/components/platform/platformUi'
import RoleFormModal from '@/pages/roles/RoleFormModal'
import { useEntitlements } from '@/hooks/useEntitlements'

export default function RolesPage() {
  const qc = useQueryClient()
  const vehicle = useEntitlements().businessType === 'vehicle'
  const [editing, setEditing] = useState<BusinessRole | null | undefined>(undefined)

  const { data: roles, isLoading, isError } = useQuery({
    queryKey: ['roles'],
    queryFn: () => rolesApi.list().then((r) => r.data.data),
  })
  const { data: catalogue } = useQuery({
    queryKey: ['permissions-catalogue'],
    queryFn: () => rolesApi.catalogue().then((r) => r.data.data),
    staleTime: 10 * 60_000,
  })

  const remove = useMutation({
    mutationFn: (role: BusinessRole) => rolesApi.remove(role.id),
    onSuccess: () => {
      void qc.invalidateQueries({ queryKey: ['roles'] })
      toast.success('Role deleted.')
    },
    // role_in_use / builtin_role_locked / permission_denied carry a message for the user.
    onError: (err) => toast.error(apiErrorMessage(err, 'Could not delete the role.')),
  })

  const columns = [
    {
      key: 'name',
      header: 'Role',
      render: (r: BusinessRole) => (
        <span className="flex items-center gap-2">
          {r.name}
          {r.is_builtin && <Badge>Built-in</Badge>}
        </span>
      ),
    },
    { key: 'base_role', header: 'Base role', render: (r: BusinessRole) => BASE_ROLE_LABEL[r.base_role] },
    { key: 'users_count', header: 'Users', render: (r: BusinessRole) => r.users_count },
    {
      key: 'actions',
      header: '',
      render: (r: BusinessRole) => (
        <div className="flex items-center gap-3">
          {r.locked ? (
            <button onClick={() => setEditing(r)} aria-label={`View ${r.name}`}
              className="flex items-center gap-1 text-xs text-gray-500 hover:underline">
              <Eye size={12} /> View
            </button>
          ) : (
            <button onClick={() => setEditing(r)} aria-label={`Edit ${r.name}`}
              className="flex items-center gap-1 text-xs text-primary-600 hover:underline">
              <Pencil size={12} /> Edit
            </button>
          )}
          {!r.is_builtin && (
            <button
              onClick={() => { if (window.confirm(`Delete the role "${r.name}"?`)) remove.mutate(r) }}
              disabled={remove.isPending}
              aria-label={`Delete ${r.name}`}
              className="flex items-center gap-1 text-xs text-red-500 hover:underline disabled:opacity-50"
            >
              <Trash2 size={12} /> Delete
            </button>
          )}
        </div>
      ),
    },
  ]

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-gray-900">Roles</h1>
          <p className="text-sm text-gray-500">
            {vehicle ? 'Choose what each role may do.' : "Choose what each role may do. A role's base decides which shop data it sees."}
          </p>
        </div>
        <button
          onClick={() => setEditing(null)}
          disabled={!catalogue}
          className="flex items-center gap-2 rounded-md bg-primary-600 px-4 h-10 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50"
        >
          <Plus size={16} /> New role
        </button>
      </div>

      {isError ? (
        <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">
          Roles could not be loaded. Refresh the page to try again.
        </p>
      ) : (
        <DataTable columns={columns} data={roles ?? []} isLoading={isLoading} emptyMessage="No roles found." />
      )}

      {editing !== undefined && catalogue && (
        <RoleFormModal catalogue={catalogue} role={editing} onClose={() => setEditing(undefined)} />
      )}
    </div>
  )
}
