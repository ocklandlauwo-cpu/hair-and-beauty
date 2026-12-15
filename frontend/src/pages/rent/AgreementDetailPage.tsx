import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import DataTable from '@/components/ui/DataTable'
import Badge from '@/components/ui/Badge'
import { apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'
import {
  WEEKDAYS, fieldErrorsOf, fmtMoney, fmtRent, rentApi,
  type PeriodStatus, type RentCorrectionRow, type RentPaymentRow, type RentPeriod, type RentTermRow,
} from '@/api/rent'
import ChangeRentDialog from './ChangeRentDialog'
import CorrectAgreementDialog from './CorrectAgreementDialog'
import RecordPaymentDialog from './RecordPaymentDialog'
import VoidPaymentDialog from './VoidPaymentDialog'
import RejectPaymentDialog from './RejectPaymentDialog'
import { PaymentStatusChip, ReceiptLink, smsLabel } from './paymentUi'

const PERIOD_CHIP: Record<PeriodStatus, { label: string; variant: 'success' | 'warning' | 'danger' | 'info' | 'default' }> = {
  paid: { label: 'Paid', variant: 'success' },
  partial: { label: 'Partly paid', variant: 'warning' },
  unpaid: { label: 'Unpaid', variant: 'danger' },
  paused: { label: 'Paused', variant: 'default' },
  current: { label: 'Current', variant: 'info' },
}

/** Schedule periods and corrections have no id of their own; the tables key them by position. */
type PeriodRow = RentPeriod & { id: number }
type CorrectionRow = RentCorrectionRow & { id: number }

const FIELD_LABEL: Record<string, string> = {
  starts_on: 'Start date', amount: 'Amount', frequency: 'Frequency', due_weekday: 'Due day', grace_days: 'Grace days',
}

function correctionValue(field: string, v: string | null): string {
  if (v === null || v === '') return '—'
  if (field === 'due_weekday') return WEEKDAYS.find(w => String(w.value) === v)?.long ?? v
  if (field === 'amount') return fmtMoney(Number(v))
  return v
}

function Card({ label, value, tone }: { label: string; value: string; tone?: 'danger' }) {
  return (
    <div className="rounded-2xl border border-warm-200 bg-white px-4 py-3">
      <p className="text-xs font-medium uppercase tracking-wide text-gray-500">{label}</p>
      <p className={`mt-1 text-lg font-semibold ${tone === 'danger' ? 'text-red-600' : 'text-gray-900'}`}>{value}</p>
    </div>
  )
}

export default function AgreementDetailPage() {
  const id = Number(useParams().id)
  const qc = useQueryClient()
  const { can } = usePermissions()
  const canManage = can('rent.manage')
  const canRecord = can('payments.record')
  const canVoid = can('payments.void')
  const canApprove = can('payments.approve')
  const [dialog, setDialog] = useState<'change' | 'correct' | 'pay' | null>(null)
  const [voiding, setVoiding] = useState<RentPaymentRow | null>(null)
  const [rejecting, setRejecting] = useState<RentPaymentRow | null>(null)
  const [editing, setEditing] = useState(false)
  const [deposit, setDeposit] = useState('')
  const [notes, setNotes] = useState('')
  const [editError, setEditError] = useState<string | null>(null)

  const { data: a, isLoading } = useQuery({
    queryKey: ['rent', 'agreement', id],
    queryFn: () => rentApi.getAgreement(id).then(r => r.data.data),
  })

  const update = useMutation({
    mutationFn: () => rentApi.updateAgreement(id, { deposit_amount: deposit.trim() === '' ? 0 : Number(deposit), notes: notes.trim() || null }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['rent'] }); setEditing(false); toast.success('Agreement updated.') },
    onError: err => setEditError(fieldErrorsOf(err) ? Object.values(fieldErrorsOf(err)!)[0] : apiErrorMessage(err, 'Could not update the agreement.')),
  })
  const paymentDone = (message: string, notice?: string | null) => {
    qc.invalidateQueries({ queryKey: ['rent'] })
    qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
    qc.invalidateQueries({ queryKey: ['sms-usage'] })
    toast.success(message)
    if (notice) toast.warning(notice)
  }
  const approve = useMutation({
    mutationFn: (paymentId: number) => rentApi.approvePayment(paymentId),
    onSuccess: res => paymentDone(`Payment approved. Receipt ${res.data.data.receipt_no}.`, res.data.sms_notice),
    onError: err => toast.error(apiErrorMessage(err, 'Could not approve the payment.')),
  })
  const resendSms = useMutation({
    mutationFn: (paymentId: number) => rentApi.resendPaymentSms(paymentId),
    onSuccess: res => (res.data.sms_notice ? toast.warning(res.data.sms_notice) : paymentDone('SMS sent to the driver.')),
    onError: err => toast.error(apiErrorMessage(err, 'Could not send the SMS.')),
  })
  const removeTerm = useMutation({
    mutationFn: (termId: number) => rentApi.deleteTerm(id, termId),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['rent'] }); toast.success('Rent change removed.') },
    onError: err => toast.error(fieldErrorsOf(err) ? Object.values(fieldErrorsOf(err)!)[0] : apiErrorMessage(err, 'Could not remove the rent change.')),
  })

  if (isLoading) return <div className="py-12 text-center text-sm text-gray-400">Loading…</div>
  if (!a) return <div className="py-12 text-center text-sm text-gray-400">Agreement not found.</div>

  const active = a.status === 'active'

  const termColumns = [
    { key: 'from', header: 'From', render: (t: RentTermRow) => t.effective_from },
    { key: 'rent', header: 'Rent', render: (t: RentTermRow) => fmtRent(t) },
    { key: 'grace', header: 'Grace days', render: (t: RentTermRow) => t.grace_days },
    ...(canManage
      ? [{
          key: 'actions', header: '',
          render: (t: RentTermRow) => t.can_delete
            ? <button type="button" onClick={() => removeTerm.mutate(t.id)} className={secondaryButton}>Delete</button>
            : null,
        }]
      : []),
  ]

  const scheduleRows = a.schedule.map((p, i) => ({ ...p, id: i }))
  const scheduleColumns = [
    { key: 'period', header: 'Period', render: (p: PeriodRow) => (p.start === p.end ? p.start : `${p.start} – ${p.end}`) },
    { key: 'due_on', header: 'Due on', render: (p: PeriodRow) => p.due_on },
    { key: 'days', header: 'Days', className: 'text-right', render: (p: PeriodRow) => p.days },
    { key: 'paused', header: 'Paused', className: 'text-right', render: (p: PeriodRow) => p.paused_days || '—' },
    { key: 'due', header: 'Due', className: 'text-right', render: (p: PeriodRow) => fmtMoney(p.due) },
    { key: 'paid', header: 'Paid', className: 'text-right', render: (p: PeriodRow) => fmtMoney(p.paid) },
    { key: 'status', header: 'Status', render: (p: PeriodRow) => <Badge variant={PERIOD_CHIP[p.status].variant}>{PERIOD_CHIP[p.status].label}</Badge> },
  ]

  const paymentColumns = [
    { key: 'date', header: 'Paid on', render: (p: RentPaymentRow) => p.paid_on },
    { key: 'amount', header: 'Amount', className: 'text-right', render: (p: RentPaymentRow) => fmtMoney(p.amount) },
    { key: 'method', header: 'Method', render: (p: RentPaymentRow) => p.payment_method },
    { key: 'ref', header: 'Reference', render: (p: RentPaymentRow) => p.reference ?? '—' },
    { key: 'state', header: 'Status', render: (p: RentPaymentRow) => <PaymentStatusChip payment={p} /> },
    { key: 'receipt', header: 'Receipt', render: (p: RentPaymentRow) => <ReceiptLink payment={p} /> },
    { key: 'sms', header: 'SMS', render: (p: RentPaymentRow) => <span title={p.sms?.error ?? undefined}>{smsLabel(p)}</span> },
    {
      key: 'notes', header: 'Notes',
      render: (p: RentPaymentRow) => p.voided_at
        ? <span className="no-underline text-red-600">Void: {p.void_reason}</span>
        : p.status === 'rejected'
          ? <span className="text-gray-600">Rejected: {p.reject_reason}</span>
          : (p.notes ?? '—'),
    },
    ...(canVoid || canApprove
      ? [{
          key: 'actions', header: '',
          render: (p: RentPaymentRow) => {
            if (p.voided_at || p.status === 'rejected') return null
            return (
              <div className="flex justify-end gap-2">
                {canApprove && p.status === 'pending' && (
                  <>
                    <button type="button" disabled={approve.isPending} onClick={() => approve.mutate(p.id)} className={primaryButton}>Approve</button>
                    <button type="button" onClick={() => setRejecting(p)} className={secondaryButton}>Reject</button>
                  </>
                )}
                {canApprove && p.status === 'approved' && p.sms?.status !== 'sent' && (
                  <button type="button" disabled={resendSms.isPending} onClick={() => resendSms.mutate(p.id)} className={secondaryButton}>Send SMS</button>
                )}
                {canVoid && <button type="button" onClick={() => setVoiding(p)} className={secondaryButton}>Void</button>}
              </div>
            )
          },
        }]
      : []),
  ]

  const correctionRows = a.corrections.map((c, i) => ({ ...c, id: i }))
  const correctionColumns = [
    { key: 'when', header: 'When', render: (c: CorrectionRow) => (c.created_at ? c.created_at.slice(0, 10) : '—') },
    { key: 'field', header: 'Changed', render: (c: CorrectionRow) => FIELD_LABEL[c.field] ?? c.field },
    { key: 'change', header: 'From → to', render: (c: CorrectionRow) => `${correctionValue(c.field, c.old_value)} → ${correctionValue(c.field, c.new_value)}` },
    { key: 'reason', header: 'Reason', render: (c: CorrectionRow) => c.reason },
    { key: 'by', header: 'By', render: (c: CorrectionRow) => c.corrected_by?.name ?? '—' },
  ]

  return (
    <div className="space-y-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="space-y-1">
          <Link to="/rent" className="text-sm text-gray-500 hover:underline">← Rent</Link>
          <h1 className="text-xl font-semibold text-gray-900">
            {a.driver ? <Link to={`/drivers/${a.driver.id}`} className="hover:underline">{a.driver.full_name}</Link> : '—'}
            {' · '}
            {a.vehicle ? <Link to={`/fleet/${a.vehicle.id}`} className="hover:underline">{a.vehicle.plate_number}</Link> : '—'}
          </h1>
          <div className="flex flex-wrap items-center gap-2 text-sm text-gray-600">
            {active ? <Badge variant="success">Active</Badge> : <Badge>Ended</Badge>}
            <span>{fmtRent(a.current_term)}</span>
            <span>· from {a.starts_on}{a.ends_on ? ` to ${a.ends_on}` : ''}</span>
          </div>
        </div>
        <div className="flex flex-wrap gap-2">
          {canManage && active && <button type="button" onClick={() => setDialog('change')} className={secondaryButton}>Change rent</button>}
          {canManage && <button type="button" onClick={() => setDialog('correct')} className={secondaryButton}>Correct</button>}
          {canRecord && <button type="button" onClick={() => setDialog('pay')} className={primaryButton}>Record payment</button>}
        </div>
      </div>

      <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
        <Card label="Due to date" value={fmtMoney(a.due_to_date)} />
        <Card label="Paid" value={fmtMoney(a.paid)} />
        <Card label="Arrears" value={fmtMoney(a.arrears)} tone={a.arrears > 0 ? 'danger' : undefined} />
        <Card label="Ahead" value={fmtMoney(a.ahead)} />
        <Card label="Days overdue" value={String(a.days_overdue)} />
      </div>

      <section className="rounded-2xl border border-warm-200 bg-white p-4">
        {editing ? (
          <form onSubmit={e => { e.preventDefault(); setEditError(null); update.mutate() }} className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <label className="text-sm text-gray-700">Deposit (TZS)
              <input type="number" min="0" step="1" value={deposit} onChange={e => setDeposit(e.target.value)} className={`${inputClass} mt-1`} />
            </label>
            <label className="text-sm text-gray-700">Notes
              <textarea rows={2} value={notes} onChange={e => setNotes(e.target.value)} className={`${inputClass} mt-1`} />
            </label>
            {editError && <p role="alert" className="text-sm text-red-600 sm:col-span-2">{editError}</p>}
            <div className="flex gap-2 sm:col-span-2">
              <button type="submit" disabled={update.isPending} className={primaryButton}>Save</button>
              <button type="button" onClick={() => setEditing(false)} className={secondaryButton}>Cancel</button>
            </div>
          </form>
        ) : (
          <div className="flex flex-wrap items-start justify-between gap-3 text-sm">
            <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
              <dt className="text-gray-500">Deposit</dt><dd>{fmtMoney(a.deposit_amount)}</dd>
              <dt className="text-gray-500">Notes</dt><dd className="whitespace-pre-line">{a.notes || '—'}</dd>
            </dl>
            {canManage && (
              <button type="button" onClick={() => { setDeposit(String(a.deposit_amount)); setNotes(a.notes ?? ''); setEditing(true) }} className={secondaryButton}>
                Edit deposit and notes
              </button>
            )}
          </div>
        )}
        <p className="mt-3 text-xs text-gray-500">Upload the signed agreement on the driver's page (Documents → Other).</p>
      </section>

      <section className="space-y-2">
        <h2 className="text-base font-semibold text-gray-900">Rent</h2>
        <DataTable columns={termColumns} data={a.terms} />
      </section>

      <section className="space-y-2">
        <h2 className="text-base font-semibold text-gray-900">Schedule</h2>
        <DataTable columns={scheduleColumns} data={scheduleRows} emptyMessage="Nothing due yet." />
      </section>

      <section className="space-y-2">
        <h2 className="text-base font-semibold text-gray-900">Payments</h2>
        <DataTable columns={paymentColumns} data={a.payments} emptyMessage="No payments yet." rowClassName={p => (p.voided_at || p.status === 'rejected' ? 'line-through text-gray-400' : p.status === 'pending' ? 'bg-amber-50/60' : undefined)} />
      </section>

      {a.corrections.length > 0 && (
        <section className="space-y-2">
          <h2 className="text-base font-semibold text-gray-900">Correction history</h2>
          <DataTable columns={correctionColumns} data={correctionRows} />
        </section>
      )}

      {dialog === 'change' && <ChangeRentDialog agreement={a} onClose={() => setDialog(null)} />}
      {dialog === 'correct' && <CorrectAgreementDialog agreement={a} onClose={() => setDialog(null)} />}
      {dialog === 'pay' && <RecordPaymentDialog agreementId={a.id} onClose={() => setDialog(null)} />}
      {voiding && <VoidPaymentDialog payment={voiding} onClose={() => setVoiding(null)} />}
      {rejecting && <RejectPaymentDialog payment={rejecting} onClose={() => setRejecting(null)} />}
    </div>
  )
}
