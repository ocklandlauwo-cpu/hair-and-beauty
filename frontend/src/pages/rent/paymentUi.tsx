import { toast } from 'sonner'
import Badge from '@/components/ui/Badge'
import { apiErrorMessage } from '@/components/platform/platformUi'
import { rentApi, type RentPaymentRow } from '@/api/rent'

/** Vehicle V3: shared bits of the payment screens (status chip, receipt link, SMS status). */

export function PaymentStatusChip({ payment }: { payment: RentPaymentRow }) {
  if (payment.voided_at) return <Badge variant="danger">Reversed</Badge>
  if (payment.status === 'pending') return <Badge variant="warning">Pending</Badge>
  if (payment.status === 'rejected') {
    return <span title={payment.reject_reason ?? undefined}><Badge variant="default">Rejected</Badge></span>
  }
  return <Badge variant="success">Approved</Badge>
}

/** Opens a PDF from the API in a new tab (fetched with the session; a plain link would not be signed in). */
export async function openPdf(fetchPdf: () => Promise<{ data: Blob }>, failure: string): Promise<void> {
  // Opened before the request so the browser does not block it as a pop-up.
  const tab = window.open('', '_blank')
  try {
    const res = await fetchPdf()
    const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }))
    if (tab) tab.location.href = url
    else window.location.assign(url)
    setTimeout(() => URL.revokeObjectURL(url), 60_000)
  } catch (err) {
    tab?.close()
    toast.error(apiErrorMessage(err, failure))
  }
}

/** Opens the receipt PDF in a new tab. */
export function openReceipt(payment: RentPaymentRow): Promise<void> {
  return openPdf(() => rentApi.receiptPdf(payment.id), 'Could not open the receipt.')
}

export function ReceiptLink({ payment }: { payment: RentPaymentRow }) {
  if (!payment.receipt_no) return <span className="text-gray-400">—</span>
  return (
    <button type="button" onClick={() => void openReceipt(payment)} className="font-medium text-primary-700 underline-offset-2 hover:underline">
      {payment.receipt_no}
    </button>
  )
}

const SMS_LABEL: Record<string, string> = { sent: 'Sent', pending: 'Sending', failed: 'Failed', skipped: 'No phone' }

export function smsLabel(payment: RentPaymentRow): string {
  if (payment.status !== 'approved') return '—'
  return payment.sms ? SMS_LABEL[payment.sms.status] ?? payment.sms.status : 'Not sent'
}
