import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { businessApi, type SmsSummaryFrequency } from '@/api/business'
import { smsApi, smsUsageLine, type SmsMessageRow } from '@/api/sms'
import { usersApi } from '@/api/users'
import { rolesApi } from '@/api/roles'
import { authApi } from '@/api/auth'
import { useAuth } from '@/contexts/AuthContext'
import { apiErrorMessage } from '@/lib/utils'
import type { User } from '@/types'

const FREQUENCIES: { value: SmsSummaryFrequency; label: string }[] = [
  { value: 'off', label: 'Off' },
  { value: 'daily', label: 'Daily' },
  { value: 'weekly', label: 'Weekly' },
  { value: 'monthly', label: 'Monthly' },
]
/** SMS a month one person receives (a summary is about one SMS). */
const PER_MONTH: Record<'daily' | 'weekly' | 'monthly', number> = { daily: 30, weekly: 4, monthly: 1 }
const LABEL: Record<'daily' | 'weekly' | 'monthly', string> = { daily: 'Daily', weekly: 'Weekly', monthly: 'Monthly' }

const select =
  'mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'

function describe(m: SmsMessageRow): string {
  if (m.kind === 'summary' && m.status === 'failed') return 'Summary failed to send'
  if (m.status === 'skipped' && m.error) return m.error
  return m.status
}

/** SMS usage, the sales-summary schedule and the latest messages (Business Settings). */
export default function SmsCard() {
  const qc = useQueryClient()
  const { user } = useAuth()
  const saved = user?.business?.sms_summary
  // Observe the shared ['me'] query (like useBusinessBrand) so a save shows at once.
  const { data: me } = useQuery<User>({
    queryKey: ['me'], queryFn: () => authApi.me().then(r => r.data.data), staleTime: 5 * 60_000, enabled: false,
  })
  const stored = (me && user && me.id === user.id ? me.business?.sms_summary : null) ?? saved

  const usage = useQuery({ queryKey: ['sms', 'usage'], queryFn: () => smsApi.usage().then(r => r.data.data) })
  const enabled = usage.data?.enabled === true
  const messages = useQuery({
    queryKey: ['sms', 'messages'],
    queryFn: () => smsApi.messages(1).then(r => r.data.data),
    enabled,
  })
  const roles = useQuery({ queryKey: ['roles'], queryFn: () => rolesApi.list().then(r => r.data.data), enabled })
  const users = useQuery({ queryKey: ['users', 'sms-recipients'], queryFn: () => usersApi.list(1).then(r => r.data.data), enabled })

  const [frequency, setFrequency] = useState<SmsSummaryFrequency>(stored?.frequency ?? 'off')
  const [recipients, setRecipients] = useState<number[]>(stored?.recipients ?? [])
  const [dirty, setDirty] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const storedKey = `${stored?.frequency ?? 'off'}|${(stored?.recipients ?? []).join(',')}`
  useEffect(() => {
    if (dirty) return
    const [f, r] = storedKey.split('|')
    setFrequency(f as SmsSummaryFrequency)
    setRecipients(r === '' ? [] : r.split(',').map(Number))
  }, [storedKey, dirty])

  const save = useMutation({
    mutationFn: () => businessApi.updateSettings({ sms_summary_frequency: frequency, sms_summary_recipients: recipients }),
    onSuccess: () => {
      qc.setQueryData<User>(['me'], (cur) =>
        cur?.business ? { ...cur, business: { ...cur.business, sms_summary: { frequency, recipients } } } : cur)
      void qc.invalidateQueries({ queryKey: ['me'] })
      setDirty(false)
      setError(null)
      toast.success('SMS settings saved.')
    },
    onError: (err) => setError(apiErrorMessage(err, 'Failed to save SMS settings.')),
  })

  if (usage.isLoading || usage.isError || !usage.data) return null

  if (!enabled) {
    const noPlan = usage.data.allowance === 0
    return (
      <section className="rounded-2xl border border-warm-200 bg-white p-6">
        <h2 className="text-sm font-semibold text-gray-900">SMS</h2>
        <p className="mt-2 text-sm text-gray-600">
          {noPlan ? 'SMS is available on the Business and Professional plans.' : 'SMS sending is not available right now.'}
        </p>
      </section>
    )
  }

  const adminRoleId = (roles.data ?? []).find(r => r.is_builtin && r.base_role === 'admin')?.id
  const admins = (users.data ?? []).filter(u =>
    u.is_active && adminRoleId !== undefined && u.role_id === adminRoleId && !!u.phone?.trim())
  const recent = (messages.data ?? []).slice(0, 10)

  const toggle = (id: number) => {
    setDirty(true)
    setRecipients(prev => prev.includes(id) ? prev.filter(x => x !== id) : [...prev, id])
  }

  return (
    <section className="space-y-4 rounded-2xl border border-warm-200 bg-white p-6">
      <h2 className="text-sm font-semibold text-gray-900">SMS</h2>
      <p className="text-sm text-gray-700">{smsUsageLine(usage.data)}</p>

      <form onSubmit={(e) => { e.preventDefault(); setError(null); save.mutate() }} className="space-y-4">
        <div>
          <label htmlFor="sms-frequency" className="block text-sm font-medium text-gray-700">Sales summary</label>
          <select id="sms-frequency" value={frequency} className={select}
            onChange={(e) => { setDirty(true); setFrequency(e.target.value as SmsSummaryFrequency) }}>
            {FREQUENCIES.map(f => <option key={f.value} value={f.value}>{f.label}</option>)}
          </select>
          {frequency !== 'off' && (
            <p className="mt-1 text-xs text-gray-500">
              {LABEL[frequency]} summaries use about {PER_MONTH[frequency]} SMS a month per person.
            </p>
          )}
        </div>

        <fieldset className="space-y-2">
          <legend className="text-sm font-medium text-gray-700">Send the summary to</legend>
          {(roles.isError || users.isError) && (
            <p className="text-xs text-gray-500">Can't load the Administrator list (needs Users or Roles access)</p>
          )}
          {!roles.isError && !users.isError && admins.length === 0 && (
            <p className="text-xs text-gray-500">No Administrator has a phone number yet. Add one on the Users page.</p>
          )}
          {admins.map(a => (
            <label key={a.id} className="flex items-center gap-2 text-sm text-gray-700">
              <input type="checkbox" checked={recipients.includes(a.id)} onChange={() => toggle(a.id)}
                className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-600" />
              {a.name} <span className="text-gray-400">{a.phone}</span>
            </label>
          ))}
        </fieldset>

        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}

        <button type="submit" disabled={save.isPending}
          className="rounded-md bg-primary-600 px-6 h-10 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
          {save.isPending ? 'Saving…' : 'Save SMS settings'}
        </button>
      </form>

      {recent.length > 0 && (
        <div>
          <h3 className="text-xs font-semibold uppercase tracking-wide text-gray-500">Recent SMS</h3>
          <ul aria-label="Recent SMS" className="mt-2 divide-y divide-warm-100 text-sm">
            {recent.map(m => (
              <li key={m.id} className="flex flex-wrap items-center justify-between gap-2 py-1.5">
                <span className="text-gray-800">
                  <span className="mr-2 text-xs uppercase text-gray-400">{m.kind === 'summary' ? 'Summary' : 'Customer'}</span>
                  {m.label}
                </span>
                <span className="text-gray-500">{m.segments} SMS · {describe(m)}</span>
              </li>
            ))}
          </ul>
        </div>
      )}
    </section>
  )
}
