import { useState } from 'react'
import { Link } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import DataTable from '@/components/ui/DataTable'
import { apiErrorMessage, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { fmtMoney, rentApi, type RentPaymentRow } from '@/api/rent'
import RejectPaymentDialog from './RejectPaymentDialog'

/** The approval queue on the Rent page (payments.approve holders): approve or reject each pending payment. */
export default function PendingPaymentsPanel() {
  const qc = useQueryClient()
  const [rejecting, setRejecting] = useState<RentPaymentRow | null>(null)

  const { data } = useQuery({
    queryKey: ['rent', 'payments', 'pending'],
    queryFn: () => rentApi.listPayments({ status: 'pending' }).then(r => r.data),
  })

  const approve = useMutation({
    mutationFn: (id: number) => rentApi.approvePayment(id),
    onSuccess: res => {
      qc.invalidateQueries({ queryKey: ['rent'] })
      qc.invalidateQueries({ queryKey: ['vehicle-summary'] })
      qc.invalidateQueries({ queryKey: ['sms-usage'] })
      toast.success(`Payment approved. Receipt ${res.data.data.receipt_no}.`)
      if (res.data.sms_notice) toast.warning(res.data.sms_notice)
    },
    onError: err => toast.error(apiErrorMessage(err, 'Could not approve the payment.')),
  })

  const rows = data?.data ?? []
  if (rows.length === 0) return null
  const total = data?.meta?.total ?? rows.length
  const amount = rows.reduce((s, p) => s + p.amount, 0)

  const columns = [
    { key: 'date', header: 'Paid on', render: (p: RentPaymentRow) => p.paid_on },
    {
      key: 'driver', header: 'Driver',
      render: (p: RentPaymentRow) => <Link to={`/rent/${p.rental_agreement_id}`} className="font-medium text-primary-700 hover:underline">{p.driver?.full_name ?? '—'}</Link>,
    },
    { key: 'plate', header: 'Vehicle', render: (p: RentPaymentRow) => p.vehicle?.plate_number ?? '—' },
    { key: 'amount', header: 'Amount', className: 'text-right', render: (p: RentPaymentRow) => fmtMoney(p.amount) },
    { key: 'method', header: 'Method', render: (p: RentPaymentRow) => p.payment_method },
    { key: 'ref', header: 'Reference', render: (p: RentPaymentRow) => p.reference ?? '—' },
    { key: 'by', header: 'Recorded by', render: (p: RentPaymentRow) => p.recorded_by?.name ?? '—' },
    {
      key: 'actions', header: '',
      render: (p: RentPaymentRow) => (
        <div className="flex justify-end gap-2">
          <button type="button" disabled={approve.isPending} onClick={() => approve.mutate(p.id)} className={primaryButton}>Approve</button>
          <button type="button" onClick={() => setRejecting(p)} className={secondaryButton}>Reject</button>
        </div>
      ),
    },
  ]

  return (
    <section aria-label="Waiting for approval" className="space-y-2 rounded-2xl border border-amber-200 bg-amber-50/60 p-4">
      <h2 className="text-base font-semibold text-amber-900">
        Waiting for approval ({total}{rows.length < total ? `, first ${rows.length} shown` : ''} · TZS {fmtMoney(amount)})
      </h2>
      <p className="text-sm text-amber-800">These payments do not reduce what drivers owe until they are approved.</p>
      <DataTable columns={columns} data={rows} />
      {rejecting && <RejectPaymentDialog payment={rejecting} onClose={() => setRejecting(null)} />}
    </section>
  )
}
