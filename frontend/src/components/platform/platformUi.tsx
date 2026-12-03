import axios from 'axios'
import { X } from 'lucide-react'
import Badge from '@/components/ui/Badge'
import type { AccessStatus } from '@/types'
import type { PaymentMethod } from '@/api/platform'
import { markErrorShown } from '@/lib/shownErrors'

export function fmtTzs(value: string | number | null | undefined): string {
  if (value === null || value === undefined || value === '') return '—'
  return `TZS ${Number(value).toLocaleString('en-US')}`
}

export function todayStr(): string {
  const d = new Date()
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

export const PAYMENT_METHOD_LABEL: Record<PaymentMethod, string> = {
  cash: 'Cash',
  bank: 'Bank',
  mpesa: 'M-Pesa',
  tigo_pesa: 'Tigo Pesa',
  airtel_money: 'Airtel Money',
  halopesa: 'HaloPesa',
  other: 'Other',
}

const STATUS: Record<AccessStatus, { label: string; variant: 'success' | 'danger' | 'warning' | 'info' | 'default' }> = {
  inactive: { label: 'Inactive', variant: 'default' },
  trial: { label: 'Trial', variant: 'info' },
  active: { label: 'Active', variant: 'success' },
  grace: { label: 'Grace', variant: 'warning' },
  read_only: { label: 'Read-only', variant: 'danger' },
}

export const STATUS_OPTIONS = Object.entries(STATUS).map(([value, s]) => ({ value: value as AccessStatus, label: s.label }))

export function StatusBadge({ status }: { status: AccessStatus }) {
  const s = STATUS[status]
  return <Badge variant={s.variant}>{s.label}</Badge>
}

/**
 * First validation message from a Laravel error response, else the message, else the fallback.
 * The caller shows it, so the global permission_denied toast is skipped for this error.
 */
export function apiErrorMessage(err: unknown, fallback: string): string {
  markErrorShown(err)
  if (!axios.isAxiosError(err)) return err instanceof Error && err.message ? err.message : fallback
  const data = err.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined
  const first = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined
  return first ?? data?.message ?? fallback
}

export const inputClass =
  'block w-full rounded-lg border border-warm-200 px-3 h-10 text-sm focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500/20'
export const primaryButton =
  'rounded-xl bg-primary-600 px-4 h-10 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50'
export const secondaryButton =
  'rounded-xl border border-warm-200 bg-white px-4 h-10 text-sm font-medium text-gray-700 hover:bg-warm-100 disabled:opacity-50'

export function Field({ id, label, error, children }: { id: string; label: string; error?: string; children: React.ReactNode }) {
  return (
    <div className="space-y-1.5">
      <label htmlFor={id} className="block text-sm font-medium text-gray-700">{label}</label>
      {children}
      {error && <p className="text-xs text-red-600">{error}</p>}
    </div>
  )
}

export function Modal({ title, onClose, children }: { title: string; onClose: () => void; children: React.ReactNode }) {
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 px-4">
      <div role="dialog" aria-label={title} className="max-h-[90vh] w-full max-w-md overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div className="mb-4 flex items-center justify-between">
          <h2 className="text-base font-semibold text-gray-900">{title}</h2>
          <button type="button" onClick={onClose} aria-label="Close dialog" className="text-gray-400 hover:text-gray-600">
            <X size={18} />
          </button>
        </div>
        {children}
      </div>
    </div>
  )
}
