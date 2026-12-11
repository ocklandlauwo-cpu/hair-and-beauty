import { useState, useMemo, useCallback, useEffect } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useForm, useController } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod/v4'
import { MapPin, Pencil, Plus, X } from 'lucide-react'
import { usersApi } from '@/api/users'
import { rolesApi, type BusinessRole } from '@/api/roles'
import { locationsApi, type Location } from '@/api/locations'
import DataTable from '@/components/ui/DataTable'
import Badge from '@/components/ui/Badge'
import UsageBadge from '@/components/UsageBadge'
import { limitFullText, useEntitlements } from '@/hooks/useEntitlements'
import { toast } from 'sonner'
import { apiErrorMessage } from '@/components/platform/platformUi'
import type { User } from '@/types'

// ── Schema factory — password required on create, optional on edit ──────────
function makeSchema(mode: 'create' | 'edit', roles: BusinessRole[], currentBase?: string, vehicle = false) {
  return z.object({
    name:        z.string().min(2, 'Name must be at least 2 characters'),
    email:       z.email('Valid email required'),
    phone:       z.union([
      z.string().trim().regex(/^\+?[0-9][0-9\s-]{6,19}$/, 'Enter a valid phone number (digits, spaces, dashes, optional +)'),
      z.literal(''),
    ]),
    password:    mode === 'create'
      ? z.string().min(8, 'Password must be at least 8 characters')
      : z.union([z.string().min(8, 'Password must be at least 8 characters'), z.literal('')]),
    // Edit: null keeps the current role (an older payload without role_id); create needs one.
    role_id:     z.number({ message: 'Choose a role' }).nullable().refine(v => mode === 'edit' || v !== null, 'Choose a role'),
    location_id: z.number().nullable().optional(),
    is_active:   z.boolean().optional(),
  }).superRefine((data, ctx) => {
    const base = roles.find(r => r.id === data.role_id)?.base_role ?? (data.role_id === null ? currentBase : undefined)
    if (!vehicle && base === 'seller' && !data.location_id) {
      ctx.addIssue({
        code: 'custom',
        path: ['location_id'],
        message: 'Location is required for sellers.',
      })
    }
  })
}

type FormValues = z.infer<ReturnType<typeof makeSchema>>

// ── Modal ──────────────────────────────────────────────────────────────────
type ModalProps =
  | { mode: 'create'; user?: never; onClose: () => void }
  | { mode: 'edit';   user: User;   onClose: () => void }

function UserFormModal({ mode, user, onClose }: ModalProps) {
  const qc = useQueryClient()
  // A vehicle business has no shops: no location field, and every user is built on the Administrator base.
  const vehicle = useEntitlements().businessType === 'vehicle'
  const [serverError, setServerError] = useState<string | null>(null)

  const { data: locations } = useQuery({
    queryKey: ['locations'],
    queryFn: () => locationsApi.list().then(r => r.data.data),
    enabled: !vehicle,
  })

  // The business's roles (built-in and custom); the user is assigned one by role_id.
  const { data: roles, isError: rolesFailed } = useQuery({
    queryKey: ['roles'],
    queryFn: () => rolesApi.list().then(r => r.data.data),
  })
  const roleList = useMemo(
    () => (roles ?? []).filter(r => !vehicle || r.base_role === 'admin'),
    [roles, vehicle],
  )

  const schema = useMemo(() => makeSchema(mode, roleList, user?.role, vehicle), [mode, roleList, user?.role, vehicle])

  const { register, handleSubmit, watch, control, setValue, getValues, formState: { errors } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: mode === 'edit' && user
      ? {
          name:        user.name,
          email:       user.email,
          phone:       user.phone ?? '',
          password:    '',
          role_id:     user.role_id ?? null,
          location_id: user.location_id,
          is_active:   user.is_active,
        }
      : {
          name:        '',
          email:       '',
          phone:       '',
          password:    '',
          role_id:     null,
          location_id: null,
          is_active:   true,
        },
  })

  const { field: locationField } = useController({ name: 'location_id', control })
  // A new user starts on the built-in Seller once the roles load. An edit never fills it in:
  // the role only changes when the select is changed.
  useEffect(() => {
    if (vehicle || mode !== 'create' || roleList.length === 0 || getValues('role_id') !== null) return
    const builtin = roleList.find(r => r.is_builtin && r.base_role === 'seller')
    if (builtin) setValue('role_id', builtin.id)
  }, [roleList, mode, vehicle, getValues, setValue])

  const selectedRoleId = watch('role_id')
  const selectedRole = roleList.find(r => r.id === selectedRoleId)?.base_role
    ?? (selectedRoleId === null && mode === 'edit' ? user?.role : undefined)

  const mutation = useMutation({
    mutationFn: (values: FormValues) => {
      if (mode === 'create') {
        return usersApi.create({
          name:        values.name,
          email:       values.email,
          phone:       values.phone || null,
          password:    values.password as string,
          role_id:     values.role_id as number,
          location_id: vehicle ? undefined : values.location_id ?? undefined,
        })
      }
      const payload: Parameters<typeof usersApi.update>[1] = {
        name:        values.name,
        email:       values.email,
        phone:       values.phone || null,
        is_active:   values.is_active,
      }
      if (!vehicle) payload.location_id = values.location_id ?? null
      if (values.password) payload.password = values.password
      // Only a role the admin picked is sent; resending the current one is not a change.
      if (values.role_id !== null && values.role_id !== user.role_id) payload.role_id = values.role_id
      return usersApi.update(user.id, payload)
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['users'] })
      qc.invalidateQueries({ queryKey: ['me'] }) // usage badge
      onClose()
    },
    onError: (err: unknown) => {
      type ApiErr = { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }
      const data = (err as ApiErr)?.response?.data
      const fieldErrors = data?.errors
      const firstField = fieldErrors ? Object.values(fieldErrors)[0]?.[0] : undefined
      const base = data?.message ?? 'An error occurred. Please try again.'
      setServerError(firstField ? `${base}: ${firstField}` : base)
    },
  })

  const activeLocations = (locations ?? []).filter(l => l.is_active)

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40">
      <div className="bg-white rounded-2xl shadow-xl p-6 w-full max-w-md">

        {/* Header */}
        <div className="flex items-center justify-between mb-5">
          <h2 className="text-base font-semibold text-gray-900">
            {mode === 'create' ? 'Add User' : 'Edit User'}
          </h2>
          <button onClick={onClose} aria-label="Close dialog"
            className="text-gray-400 hover:text-gray-600">
            <X size={18} />
          </button>
        </div>

        <form
          onSubmit={handleSubmit(values => { setServerError(null); mutation.mutate(values) })}
          className="space-y-4"
        >
          {/* Name */}
          <div>
            <label htmlFor="u-name" className="block text-sm font-medium text-gray-700">Name</label>
            <input id="u-name" type="text" {...register('name')}
              className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
            {errors.name && <p className="mt-1 text-xs text-red-600">{errors.name.message}</p>}
          </div>

          {/* Email */}
          <div>
            <label htmlFor="u-email" className="block text-sm font-medium text-gray-700">Email</label>
            <input id="u-email" type="email" {...register('email')}
              className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
            {errors.email && <p className="mt-1 text-xs text-red-600">{errors.email.message}</p>}
          </div>

          {/* Phone (optional) */}
          <div>
            <label htmlFor="u-phone" className="block text-sm font-medium text-gray-700">
              Phone <span className="font-normal text-gray-400">(optional)</span>
            </label>
            <input id="u-phone" type="tel" placeholder="+255 712 345 678" {...register('phone')}
              className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
            {errors.phone && <p className="mt-1 text-xs text-red-600">{errors.phone.message}</p>}
          </div>

          {/* Password */}
          <div>
            <label htmlFor="u-password" className="block text-sm font-medium text-gray-700">
              Password
              {mode === 'edit' && (
                <span className="ml-1 text-xs font-normal text-gray-400">
                  (leave blank to keep current)
                </span>
              )}
            </label>
            <input id="u-password" type="password" {...register('password')}
              className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
            {errors.password && <p className="mt-1 text-xs text-red-600">{errors.password.message}</p>}
          </div>

          {/* Role */}
          <div>
            <label htmlFor="u-role" className="block text-sm font-medium text-gray-700">Role</label>
            <select id="u-role" {...register('role_id', { setValueAs: v => (v === '' || v === null ? null : Number(v)) })}
              className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600">
              {roleList.length === 0 && <option value="">{rolesFailed ? 'Roles could not be loaded' : 'Loading roles…'}</option>}
              {vehicle && mode === 'create' && roleList.length > 0 && <option value="">Choose a role</option>}
              {mode === 'edit' && roleList.length > 0 && user?.role_id == null && (
                <option value="">Current role ({user?.role.replace(/_/g, ' ')})</option>
              )}
              {roleList.map(r => (
                <option key={r.id} value={r.id}>{r.name}</option>
              ))}
            </select>
            {rolesFailed && roleList.length === 0 && (
              <p role="alert" className="mt-1 text-xs text-red-600">Roles could not be loaded. Close this form and refresh the page to try again.</p>
            )}
            {errors.role_id && <p className="mt-1 text-xs text-red-600">{errors.role_id.message}</p>}
          </div>

          {/* Location (retail only) */}
          {!vehicle && <div>
            <label htmlFor="u-location" className="block text-sm font-medium text-gray-700">
              Location
              {selectedRole === 'seller' && <span className="ml-1 text-red-500">*</span>}
            </label>
            <select
              id="u-location"
              value={locationField.value ?? ''}
              onChange={e => locationField.onChange(
                e.target.value === '' ? null : Number(e.target.value)
              )}
              onBlur={locationField.onBlur}
              className="mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
            >
              <option value="">— None —</option>
              {activeLocations.map(l => (
                <option key={l.id} value={l.id}>{l.name} ({l.type})</option>
              ))}
            </select>
            {errors.location_id && (
              <p className="mt-1 text-xs text-red-600">
                {errors.location_id.message ?? 'Location is required for sellers.'}
              </p>
            )}
          </div>}

          {/* Is Active — edit only */}
          {mode === 'edit' && (
            <div className="flex items-center gap-2">
              <input id="u-active" type="checkbox" {...register('is_active')}
                className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-600" />
              <label htmlFor="u-active" className="text-sm font-medium text-gray-700">Active</label>
            </div>
          )}

          {/* Server error */}
          {serverError && (
            <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{serverError}</p>
          )}

          {/* Actions */}
          <div className="flex justify-end gap-3 pt-2">
            <button type="button" onClick={onClose}
              className="h-10 px-4 text-sm text-gray-600 hover:text-gray-800">
              Cancel
            </button>
            <button type="submit" disabled={mutation.isPending}
              className="h-10 px-4 rounded-md bg-primary-600 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
              {mutation.isPending ? 'Saving…' : mode === 'create' ? 'Add User' : 'Save Changes'}
            </button>
          </div>
        </form>
      </div>
    </div>
  )
}

// ── Location Coordinates Modal ─────────────────────────────────────────────
function LocationCoordinatesModal({ location, onClose }: { location: Location; onClose: () => void }) {
  const qc = useQueryClient()
  const [lat, setLat] = useState(location.geofence_lat ?? '')
  const [lng, setLng] = useState(location.geofence_lng ?? '')
  const [radius, setRadius] = useState(String(location.geofence_radius_m || 2000))
  const [gpsError, setGpsError] = useState<string | null>(null)
  const [gpsLoading, setGpsLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const mutation = useMutation({
    mutationFn: () => locationsApi.updateGeofence(location.id, {
      geofence_lat: Number(lat),
      geofence_lng: Number(lng),
      geofence_radius_m: Number(radius) || 2000,
    }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['locations'] })
      onClose()
    },
    onError: () => setError('Failed to save coordinates. Check the values and try again.'),
  })

  const useGps = () => {
    setGpsError(null)
    setGpsLoading(true)
    navigator.geolocation.getCurrentPosition(
      pos => {
        setLat(String(pos.coords.latitude))
        setLng(String(pos.coords.longitude))
        setGpsLoading(false)
      },
      () => { setGpsError('Could not get GPS location. Please allow location access.'); setGpsLoading(false) },
      { enableHighAccuracy: true, timeout: 10000 },
    )
  }

  const canSave = lat !== '' && lng !== '' && !isNaN(Number(lat)) && !isNaN(Number(lng))

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40">
      <div className="bg-white rounded-2xl shadow-xl p-6 w-full max-w-sm space-y-4">
        <div className="flex items-center justify-between">
          <h2 className="text-base font-semibold text-gray-900">
            Shop Coordinates — {location.name}
          </h2>
          <button onClick={onClose} aria-label="Close" className="text-gray-400 hover:text-gray-600">
            <X size={18} />
          </button>
        </div>

        <p className="text-xs text-gray-500">
          Sellers assigned to this shop must be within <strong>{Number(radius) / 1000} km</strong> to check in or out.
        </p>

        <button
          type="button"
          onClick={useGps}
          disabled={gpsLoading}
          className="flex w-full items-center justify-center gap-2 rounded-md border border-primary-300 h-9 text-sm text-primary-700 hover:bg-primary-50 disabled:opacity-50"
        >
          <MapPin size={14} />
          {gpsLoading ? 'Getting GPS…' : 'Use My Current Location'}
        </button>
        {gpsError && <p className="text-xs text-red-600">{gpsError}</p>}

        <div className="grid grid-cols-2 gap-3">
          <div>
            <label className="block text-xs font-medium text-gray-700 mb-1">Latitude</label>
            <input
              type="number"
              step="any"
              value={lat}
              onChange={e => setLat(e.target.value)}
              placeholder="-6.7924"
              className="block w-full rounded-md border border-gray-300 h-9 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
            />
          </div>
          <div>
            <label className="block text-xs font-medium text-gray-700 mb-1">Longitude</label>
            <input
              type="number"
              step="any"
              value={lng}
              onChange={e => setLng(e.target.value)}
              placeholder="39.2083"
              className="block w-full rounded-md border border-gray-300 h-9 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
            />
          </div>
        </div>

        <div>
          <label className="block text-xs font-medium text-gray-700 mb-1">Radius (metres)</label>
          <input
            type="number"
            min={100}
            max={50000}
            value={radius}
            onChange={e => setRadius(e.target.value)}
            className="block w-full rounded-md border border-gray-300 h-9 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600"
          />
          <p className="mt-1 text-xs text-gray-400">Default 2000 m (2 km)</p>
        </div>

        {error && <p className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}

        <div className="flex gap-3 pt-1">
          <button type="button" onClick={onClose}
            className="flex-1 h-10 rounded-md border border-gray-200 text-sm hover:bg-gray-50">
            Cancel
          </button>
          <button
            type="button"
            disabled={!canSave || mutation.isPending}
            onClick={() => mutation.mutate()}
            className="flex-1 h-10 rounded-md bg-primary-600 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50"
          >
            {mutation.isPending ? 'Saving…' : 'Save Coordinates'}
          </button>
        </div>
      </div>
    </div>
  )
}

// ── Table column definitions ───────────────────────────────────────────────
const BASE_COLUMNS = [
  { key: 'name',  header: 'Name' },
  { key: 'email', header: 'Email' },
  {
    key: 'phone',
    header: 'Phone',
    render: (u: User) => u.phone ?? <span className="text-gray-400">—</span>,
  },
  {
    key: 'is_active',
    header: 'Status',
    render: (u: User) => (
      <Badge variant={u.is_active ? 'success' : 'danger'}>
        {u.is_active ? 'Active' : 'Inactive'}
      </Badge>
    ),
  },
]

// ── Page ──────────────────────────────────────────────────────────────────
export default function UsersPage() {
  const [modalMode, setModalMode]     = useState<'create' | 'edit' | null>(null)
  const [editingUser, setEditingUser] = useState<User | null>(null)
  const [pendingToggleId, setPendingToggleId] = useState<number | null>(null)
  const [coordLocation, setCoordLocation] = useState<Location | null>(null)
  const access = useEntitlements()
  const vehicle = access.businessType === 'vehicle'
  const usersFull = access.isFull('users')
  const usersMax = access.limit('users')?.max ?? null

  const qc = useQueryClient()

  const { data, isLoading } = useQuery({
    queryKey: ['users'],
    queryFn: () => usersApi.list().then(r => r.data),
  })

  const { data: locationsList } = useQuery({
    queryKey: ['locations'],
    queryFn: () => locationsApi.list().then(r => r.data.data),
    enabled: !vehicle,
  })

  const { data: roles } = useQuery({
    queryKey: ['roles'],
    queryFn: () => rolesApi.list().then(r => r.data.data),
  })
  const roleName = useMemo(() => {
    const m = new Map<number, string>()
    for (const r of roles ?? []) m.set(r.id, r.name)
    return m
  }, [roles])

  const locationMap = useMemo(() => {
    const m = new Map<number, string>()
    for (const l of locationsList ?? []) m.set(l.id, l.name)
    return m
  }, [locationsList])

  const toggleMutation = useMutation({
    mutationFn: ({ id, is_active }: { id: number; is_active: boolean }) =>
      usersApi.update(id, { is_active }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['users'] })
      void qc.invalidateQueries({ queryKey: ['me'] })
      setPendingToggleId(null)
    },
    onError: (err) => {
      toast.error(apiErrorMessage(err, 'Could not update the user.'))
      setPendingToggleId(null)
    },
  })

  const openCreate = () => { setEditingUser(null); setModalMode('create') }
  const openEdit   = useCallback((u: User) => { setEditingUser(u); setModalMode('edit') }, [])
  const closeModal = () => { setModalMode(null); setEditingUser(null) }

  const columns = useMemo(() => [
    ...BASE_COLUMNS.slice(0, 3),
    {
      key: 'role',
      header: 'Role',
      render: (u: User) => (
        <Badge>{(u.role_id != null && roleName.get(u.role_id)) || u.role.replace(/_/g, ' ')}</Badge>
      ),
    },
    ...BASE_COLUMNS.slice(3),
    ...(vehicle ? [] : [{
      key: 'location',
      header: 'Location',
      render: (u: User) => u.location_id ? (locationMap.get(u.location_id) ?? '—') : '—',
    }]),
    {
      key: 'actions',
      header: '',
      render: (u: User) => (
        <div className="flex items-center gap-3">
          <button
            onClick={() => openEdit(u)}
            aria-label={`Edit ${u.name}`}
            className="flex items-center gap-1 text-xs text-primary-600 hover:underline"
          >
            <Pencil size={12} /> Edit
          </button>
          {!vehicle && u.role === 'seller' && u.location_id && (
            <button
              onClick={() => {
                const loc = (locationsList ?? []).find(l => l.id === u.location_id)
                if (loc) setCoordLocation(loc)
              }}
              aria-label={`Set coordinates for ${u.name}'s shop`}
              className="flex items-center gap-1 text-xs text-gray-500 hover:text-primary-600 hover:underline"
            >
              <MapPin size={12} /> Coordinates
            </button>
          )}
          <button
            onClick={() => {
              setPendingToggleId(u.id)
              toggleMutation.mutate({ id: u.id, is_active: !u.is_active })
            }}
            disabled={pendingToggleId === u.id}
            aria-label={u.is_active ? `Deactivate ${u.name}` : `Activate ${u.name}`}
            className={`text-xs hover:underline disabled:opacity-50 ${u.is_active ? 'text-red-500' : 'text-green-600'}`}
          >
            {pendingToggleId === u.id ? '…' : u.is_active ? 'Deactivate' : 'Activate'}
          </button>
        </div>
      ),
    },
  ], [vehicle, openEdit, roleName, locationMap, locationsList, pendingToggleId, toggleMutation.mutate, setCoordLocation])

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <h1 className="text-xl font-semibold text-gray-900">User Management</h1>
        <button
          onClick={openCreate}
          disabled={usersFull}
          title={usersFull && usersMax !== null ? limitFullText('users', usersMax) : undefined}
          className="flex items-center gap-2 rounded-md bg-primary-600 px-4 h-10 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50 disabled:cursor-not-allowed"
        >
          <Plus size={16} /> Add User
        </button>
      </div>
      <UsageBadge limit="users" />

      <DataTable
        columns={columns}
        data={data?.data ?? []}
        isLoading={isLoading}
        emptyMessage="No users found."
      />

      {modalMode === 'edit' && editingUser && (
        <UserFormModal mode="edit" user={editingUser} onClose={closeModal} />
      )}
      {modalMode === 'create' && (
        <UserFormModal mode="create" onClose={closeModal} />
      )}
      {coordLocation && (
        <LocationCoordinatesModal location={coordLocation} onClose={() => setCoordLocation(null)} />
      )}
    </div>
  )
}
