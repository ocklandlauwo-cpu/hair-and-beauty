import { useState } from 'react'
import DataTable from '@/components/ui/DataTable'
import type { PlatformEntry, PlatformPlan } from '@/api/platform'
import { PAYMENT_METHOD_LABEL, fmtTzs } from './platformUi'
import VoidEntryDialog from './VoidEntryDialog'

const ADDON_LABEL = { branch: 'shop', user: 'user', sms: 'SMS' } as const

function describe(e: PlatformEntry, planName: (id: number | null) => string | null): string {
  if (e.type === 'addon') return `Add-on: ${e.addon_quantity ?? ''} ${e.addon_type ? ADDON_LABEL[e.addon_type] : ''}`.trim()
  if (e.type === 'extension') return 'Extension'
  const cycle = e.billing_cycle === 'annual' ? 'annual' : e.billing_cycle === 'monthly' ? 'monthly' : null
  return `${planName(e.plan_id) ?? 'Subscription'}${cycle ? ` (${cycle})` : ''}`
}

interface Props {
  businessId: number
  entries: PlatformEntry[]
  plans: PlatformPlan[]
}

export default function EntriesTable({ businessId, entries, plans }: Props) {
  const [voiding, setVoiding] = useState<PlatformEntry | null>(null)
  const planName = (id: number | null) => plans.find((p) => p.id === id)?.name ?? null

  return (
    <>
      <DataTable<PlatformEntry>
        data={entries}
        emptyMessage="No subscription entries yet."
        rowClassName={(e) => (e.voided_at ? 'line-through text-gray-400 bg-gray-50' : undefined)}
        columns={[
          { key: 'created_at', header: 'Recorded', render: (e) => e.created_at?.slice(0, 10) ?? '—' },
          { key: 'type', header: 'Entry', render: (e) => describe(e, planName) },
          {
            key: 'period',
            header: 'Period',
            render: (e) => (e.period_start || e.period_end ? `${e.period_start ?? '…'} → ${e.period_end ?? '…'}` : '—'),
          },
          { key: 'amount', header: 'Amount', render: (e) => fmtTzs(e.amount) },
          {
            key: 'payment_method',
            header: 'Method',
            render: (e) => (e.payment_method ? PAYMENT_METHOD_LABEL[e.payment_method] : '—')
              + (e.payment_reference ? ` · ${e.payment_reference}` : ''),
          },
          { key: 'paid_at', header: 'Paid on', render: (e) => e.paid_at ?? '—' },
          {
            key: 'note',
            header: 'Note',
            render: (e) => (
              <div className="space-y-0.5">
                {e.note && <span className="block">{e.note}</span>}
                {e.voided_at && <span className="block text-xs text-red-600">Voided: {e.void_reason}</span>}
              </div>
            ),
          },
          {
            key: 'actions',
            header: '',
            render: (e) => (e.voided_at ? null : (
              <button
                type="button"
                onClick={() => setVoiding(e)}
                className="text-xs font-semibold text-red-600 hover:underline"
              >
                Void
              </button>
            )),
          },
        ]}
      />
      {voiding && <VoidEntryDialog businessId={businessId} entry={voiding} onClose={() => setVoiding(null)} />}
    </>
  )
}
