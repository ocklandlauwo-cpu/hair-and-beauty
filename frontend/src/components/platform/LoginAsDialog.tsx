import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useMutation } from '@tanstack/react-query'
import { platformApi, type PlatformBusinessUser } from '@/api/platform'
import { useAuth } from '@/contexts/AuthContext'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from './platformUi'

interface Props {
  businessId: number
  businessActive: boolean
  users: PlatformBusinessUser[]
  onClose: () => void
}

/** Starts a two-hour "log in as" session for one of the business's active admins. */
export default function LoginAsDialog({ businessId, businessActive, users, onClose }: Props) {
  const { startImpersonation } = useAuth()
  const navigate = useNavigate()
  // The server marks the choices: built-in Administrators first, so a restricted admin-based
  // custom role is only offered when the business has no active built-in Administrator.
  const admins = users.filter((u) => u.role === 'admin' && u.is_active && u.can_impersonate !== false)
  const [userId, setUserId] = useState<string>(admins[0] ? String(admins[0].id) : '')
  const [error, setError] = useState<string | null>(null)

  const start = useMutation({
    mutationFn: (id: number) => platformApi.impersonate(businessId, id).then((r) => r.data.data),
    onSuccess: (session) => {
      startImpersonation(session.token, session.user, session.expires_at)
      navigate('/', { replace: true })
    },
    onError: (err) => setError(apiErrorMessage(err, 'Could not log in as this admin.')),
  })

  const blocked = !businessActive
    ? 'This business is inactive. Reactivate it first.'
    : admins.length === 0
      ? 'This business has no active admin.'
      : null

  return (
    <Modal title="Log in as" onClose={onClose}>
      <form
        onSubmit={(e) => { e.preventDefault(); if (userId) { setError(null); start.mutate(Number(userId)) } }}
        className="space-y-4"
      >
        {blocked ? (
          <p className="text-sm text-gray-600">{blocked}</p>
        ) : (
          <Field id="la-user" label="Admin">
            <select id="la-user" value={userId} onChange={(e) => setUserId(e.target.value)} className={inputClass}>
              {admins.map((u) => <option key={u.id} value={u.id}>{u.name}{u.email ? ` (${u.email})` : ''}</option>)}
            </select>
          </Field>
        )}
        <p className="text-xs text-gray-500">The session lasts up to 2 hours and is logged. Read-only and grace rules apply as for the admin.</p>
        {error && <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={!!blocked || start.isPending} className={primaryButton}>
            {start.isPending ? 'Starting…' : 'Log in'}
          </button>
        </div>
      </form>
    </Modal>
  )
}
