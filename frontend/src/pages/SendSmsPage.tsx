import { useMemo, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { smsApi, smsSegments, type SmsSendResult } from '@/api/sms'
import { clientsApi, type Client } from '@/api/clients'
import { apiErrorMessage } from '@/lib/utils'

/** The backend accepts at most this many customers per send. */
const MAX_CUSTOMERS = 1000

const hasPhone = (c: Client) => !!c.phone?.trim()

/** Text a message to selected customers (sms.send + Customers module). */
export default function SendSmsPage() {
  const qc = useQueryClient()
  const [message, setMessage] = useState('')
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [selected, setSelected] = useState<Set<number>>(new Set())
  const [result, setResult] = useState<SmsSendResult | null>(null)
  const [error, setError] = useState<string | null>(null)

  const usage = useQuery({ queryKey: ['sms', 'usage'], queryFn: () => smsApi.usage().then(r => r.data.data) })
  const clients = useQuery({
    queryKey: ['sms', 'clients', page, search],
    queryFn: () => clientsApi.list(page, undefined, search || undefined).then(r => r.data),
    placeholderData: (prev) => prev,
  })

  const rows = clients.data?.data ?? []
  const selectable = rows.filter(hasPhone)
  const segments = smsSegments(message)
  const needed = selected.size * segments
  const left = usage.data?.left ?? 0
  const enabled = usage.data?.enabled === true
  const short = needed > left
  const allOnPage = selectable.length > 0 && selectable.every(c => selected.has(c.id))

  const send = useMutation({
    mutationFn: () => smsApi.sendToCustomers({ message, client_ids: [...selected] }),
    onSuccess: (res) => {
      setResult(res.data.data)
      setError(null)
      setSelected(new Set())
      void qc.invalidateQueries({ queryKey: ['sms'] })
    },
    onError: (err) => { setResult(null); setError(apiErrorMessage(err, 'Could not send the SMS.')) },
  })

  const toggle = (id: number) => setSelected(prev => {
    const next = new Set(prev)
    if (!next.delete(id) && next.size < MAX_CUSTOMERS) next.add(id)
    return next
  })
  const togglePage = () => setSelected(prev => {
    const next = new Set(prev)
    for (const c of selectable) {
      if (allOnPage) next.delete(c.id)
      else if (next.size < MAX_CUSTOMERS) next.add(c.id)
    }
    return next
  })

  const canSend = enabled && segments > 0 && selected.size > 0 && !short && !send.isPending
  const meta = clients.data?.meta
  const lastPage = useMemo(() => meta?.last_page ?? 1, [meta])

  return (
    <div className="mx-auto max-w-3xl space-y-5">
      <h1 className="text-xl font-semibold text-gray-900">Send SMS</h1>

      {usage.data && !enabled && (
        <p className="rounded-md bg-amber-50 p-3 text-sm text-amber-800">
          {usage.data.allowance === 0
            ? 'SMS is available on the Business and Professional plans.'
            : 'SMS sending is not available right now.'}
        </p>
      )}
      {usage.data && enabled && <p className="text-sm text-gray-600">You have {left} SMS left this month.</p>}

      <div className="space-y-1">
        <label htmlFor="sms-message" className="block text-sm font-medium text-gray-700">Message</label>
        <textarea id="sms-message" rows={4} value={message} onChange={e => setMessage(e.target.value)}
          className="block w-full rounded-md border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        <p className="text-xs text-gray-500">{message.length} characters</p>
        <p className="text-xs text-gray-500">{`${segments} SMS per customer`}</p>
      </div>

      <div className="space-y-2 rounded-2xl border border-warm-200 bg-white p-4">
        <input type="search" aria-label="Search customers" placeholder="Search customers" value={search}
          onChange={e => { setSearch(e.target.value); setPage(1) }}
          className="block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600" />
        <label className="flex items-center gap-2 text-sm font-medium text-gray-700">
          <input type="checkbox" checked={allOnPage} disabled={selectable.length === 0} onChange={togglePage}
            className="h-4 w-4 rounded border-gray-300" />
          Select all with a phone
        </label>
        <ul className="max-h-80 divide-y divide-warm-100 overflow-y-auto text-sm">
          {rows.map(c => (
            <li key={c.id}>
              <label className={`flex items-center gap-2 py-1.5 ${hasPhone(c) ? 'text-gray-800' : 'text-gray-400'}`}>
                <input type="checkbox" aria-label={c.name} checked={selected.has(c.id)} disabled={!hasPhone(c)}
                  onChange={() => toggle(c.id)} className="h-4 w-4 rounded border-gray-300" />
                <span>{c.name}</span>
                <span className="ml-auto text-xs">{hasPhone(c) ? c.phone : 'No phone'}</span>
              </label>
            </li>
          ))}
          {clients.isSuccess && rows.length === 0 && <li className="py-3 text-gray-400">No customers found.</li>}
        </ul>
        {lastPage > 1 && (
          <div className="flex items-center justify-between text-sm">
            <button type="button" disabled={page <= 1} onClick={() => setPage(p => p - 1)} className="text-primary-600 disabled:text-gray-300">Previous</button>
            <span className="text-gray-500">Page {page} of {lastPage}</span>
            <button type="button" disabled={page >= lastPage} onClick={() => setPage(p => p + 1)} className="text-primary-600 disabled:text-gray-300">Next</button>
          </div>
        )}
      </div>

      {selected.size > 0 && segments > 0 && (
        <p className="text-sm text-gray-700">
          {selected.size} {selected.size === 1 ? 'customer' : 'customers'} × {segments} SMS = {needed} of your {left} left
        </p>
      )}
      {selected.size >= MAX_CUSTOMERS && (
        <p className="text-sm text-amber-700">You can send to at most 1,000 customers at a time.</p>
      )}
      {short && <p className="text-sm text-red-600">You need {needed} SMS but have {left} left.</p>}
      {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
      {result && (
        <p role="status" className="text-sm text-green-700">
          Sent {result.sent} · Failed {result.failed} · Skipped {result.skipped}
        </p>
      )}

      <button type="button" disabled={!canSend} onClick={() => { setError(null); setResult(null); send.mutate() }}
        className="rounded-md bg-primary-600 px-6 h-10 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
        {send.isPending ? 'Sending…' : 'Send SMS'}
      </button>
    </div>
  )
}
