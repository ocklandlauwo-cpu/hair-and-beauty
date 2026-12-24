import { useState } from 'react'
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ClipboardList, Plus, Printer, Trash2, X } from 'lucide-react'
import { ordersApi, ORDER_STATUS_LABELS, type CustomerOrder, type OrderStatus } from '@/api/orders'
import { clientsApi } from '@/api/clients'
import { productsApi } from '@/api/products'
import { servicesApi } from '@/api/services'
import { locationsApi } from '@/api/locations'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { usersApi } from '@/api/users'
import { useAuth } from '@/contexts/AuthContext'
import { usePermissions } from '@/hooks/usePermissions'
import Badge from '@/components/ui/Badge'
import { apiErrorMessage } from '@/lib/utils'

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const tzs = (v: string | number) => `TZS ${Number(v).toLocaleString('en-US', { maximumFractionDigits: 0 })}`
const field = 'mt-1 block h-9 w-full rounded-md border border-gray-300 px-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'
const statusVariant: Record<OrderStatus, 'default' | 'info' | 'warning' | 'success' | 'primary' | 'danger'> = {
  quotation: 'default', confirmed: 'info', in_progress: 'warning', completed: 'primary', delivered: 'success', cancelled: 'danger',
}

interface ProductRow { product_id: number | ''; quantity: string; unit: 'base' | 'pack' }
interface ServiceRow { service_id: number | ''; quantity: string; duplex: boolean }

/** New order (a quotation): customer, shop, deadline, product and service lines. */
function NewOrderForm({ onClose, onCreated }: { onClose: () => void; onCreated: (o: CustomerOrder) => void }) {
  const { user } = useAuth()
  const isAdmin = user?.role === 'admin'
  const [locationId, setLocationId] = useState<number | ''>(isAdmin ? '' : (user?.location_id ?? ''))
  const [clientId, setClientId] = useState<number | ''>('')
  const [dueDate, setDueDate] = useState('')
  const [notes, setNotes] = useState('')
  const [products, setProducts] = useState<ProductRow[]>([])
  const [services, setServices] = useState<ServiceRow[]>([])
  const [error, setError] = useState<string | null>(null)

  const { data: locations } = useQuery({ queryKey: ['locations'], queryFn: () => locationsApi.list().then(r => r.data.data), enabled: isAdmin })
  const shops = (locations ?? []).filter(l => l.type === 'shop' && l.is_active)
  const shopId = isAdmin ? (locationId === '' && shops.length === 1 ? shops[0].id : locationId) : locationId
  const { data: clients } = useQuery({
    queryKey: ['clients', 'orders', shopId],
    queryFn: () => clientsApi.list(1, shopId === '' ? undefined : shopId).then(r => r.data.data),
  })
  const { data: productList } = useQuery({ queryKey: ['products', 'all-for-orders'], queryFn: () => productsApi.list({ per_page: 500 }).then(r => r.data.data) })
  const { data: serviceList } = useQuery({ queryKey: ['services', 'for-sale'], queryFn: () => servicesApi.list(true).then(r => r.data.data) })

  const mutation = useMutation({
    mutationFn: () => ordersApi.create({
      client_id: Number(clientId), location_id: isAdmin && shopId !== '' ? shopId : undefined,
      due_date: dueDate || null, notes: notes.trim() || null,
      items: products.map(p => ({ product_id: Number(p.product_id), quantity: Number(p.quantity), unit: p.unit })),
      services: services.map(s => ({ service_id: Number(s.service_id), quantity: Number(s.quantity), duplex: s.duplex })),
    }),
    onSuccess: (res) => onCreated(res.data.data),
    onError: (err) => setError(apiErrorMessage(err, 'Could not save the order.')),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    if (clientId === '') { setError('Choose the customer.'); return }
    if (products.length + services.length === 0) { setError('Add at least one product or service.'); return }
    if (products.some(p => p.product_id === '' || !(Number(p.quantity) > 0)) || services.some(s => s.service_id === '' || !(Number.isInteger(Number(s.quantity)) && Number(s.quantity) >= 1))) {
      setError('Choose an item and a quantity on every line.'); return
    }
    setError(null)
    mutation.mutate()
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40" role="dialog" aria-modal="true" aria-label="New order">
      <form onSubmit={submit} className="max-h-[90vh] w-full max-w-2xl space-y-4 overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div className="flex items-center justify-between">
          <h2 className="text-base font-semibold text-gray-900">New order (quotation)</h2>
          <button type="button" onClick={onClose} aria-label="Close dialog" className="text-gray-400 hover:text-gray-600"><X size={18} /></button>
        </div>
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
          {isAdmin && shops.length > 1 && (
            <div>
              <label htmlFor="or-shop" className="text-xs text-gray-500">Shop</label>
              <select id="or-shop" value={locationId} onChange={e => { setLocationId(e.target.value === '' ? '' : Number(e.target.value)); setClientId('') }} className={field}>
                <option value="">Select…</option>
                {shops.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
              </select>
            </div>
          )}
          <div className="col-span-2">
            <label htmlFor="or-client" className="text-xs text-gray-500">Customer</label>
            <select id="or-client" value={clientId} onChange={e => setClientId(e.target.value === '' ? '' : Number(e.target.value))} className={field}>
              <option value="">Select…</option>
              {(clients ?? []).map(c => <option key={c.id} value={c.id}>{c.name}{c.phone ? ` (${c.phone})` : ''}</option>)}
            </select>
          </div>
          <div>
            <label htmlFor="or-due" className="text-xs text-gray-500">Collection deadline</label>
            <input id="or-due" type="date" value={dueDate} onChange={e => setDueDate(e.target.value)} className={field} />
          </div>
        </div>
        {(clients ?? []).length === 0 && <p className="text-xs text-gray-400">Add the customer on the Clients page first.</p>}

        <fieldset className="space-y-2 rounded-md border border-gray-200 p-3">
          <legend className="px-1 text-sm font-medium text-gray-700">Products</legend>
          {products.map((p, idx) => {
            const product = productList?.find(x => x.id === p.product_id)
            return (
              <div key={idx} className="flex items-end gap-2">
                <div className="flex-1">
                  <label htmlFor={`or-prod-${idx}`} className="text-xs text-gray-500">Product</label>
                  <select id={`or-prod-${idx}`} value={p.product_id} onChange={e => setProducts(rs => rs.map((r, j) => j === idx ? { ...r, product_id: e.target.value === '' ? '' : Number(e.target.value), unit: 'base' } : r))} className={field}>
                    <option value="">Select…</option>
                    {(productList ?? []).map(x => <option key={x.id} value={x.id}>{x.name}</option>)}
                  </select>
                </div>
                {product?.pack_size ? (
                  <div className="w-32">
                    <label htmlFor={`or-unit-${idx}`} className="text-xs text-gray-500">By</label>
                    <select id={`or-unit-${idx}`} value={p.unit} onChange={e => setProducts(rs => rs.map((r, j) => j === idx ? { ...r, unit: e.target.value as 'base' | 'pack' } : r))} className={field}>
                      <option value="base">Single</option>
                      <option value="pack">{product.pack_name} of {product.pack_size}</option>
                    </select>
                  </div>
                ) : null}
                <div className="w-24">
                  <label htmlFor={`or-pqty-${idx}`} className="text-xs text-gray-500">Qty</label>
                  <input id={`or-pqty-${idx}`} type="number" min={0} step="any" value={p.quantity} onChange={e => setProducts(rs => rs.map((r, j) => j === idx ? { ...r, quantity: e.target.value } : r))} className={field} />
                </div>
                <button type="button" aria-label={`Remove product ${idx + 1}`} onClick={() => setProducts(rs => rs.filter((_, j) => j !== idx))} className="h-9 text-gray-300 hover:text-red-500"><Trash2 size={14} /></button>
              </div>
            )
          })}
          <button type="button" onClick={() => setProducts(rs => [...rs, { product_id: '', quantity: '1', unit: 'base' }])} className="flex items-center gap-1 text-xs font-medium text-primary-700 hover:underline"><Plus size={12} /> Add product</button>
        </fieldset>

        <fieldset className="space-y-2 rounded-md border border-gray-200 p-3">
          <legend className="px-1 text-sm font-medium text-gray-700">Services</legend>
          {services.map((s, idx) => {
            const service = serviceList?.find(x => x.id === s.service_id)
            return (
              <div key={idx} className="flex items-end gap-2">
                <div className="flex-1">
                  <label htmlFor={`or-serv-${idx}`} className="text-xs text-gray-500">Service</label>
                  <select id={`or-serv-${idx}`} value={s.service_id} onChange={e => setServices(rs => rs.map((r, j) => j === idx ? { ...r, service_id: e.target.value === '' ? '' : Number(e.target.value), duplex: false } : r))} className={field}>
                    <option value="">Select…</option>
                    {(serviceList ?? []).map(x => <option key={x.id} value={x.id}>{x.name} — {Number(x.price).toLocaleString('en-US')} / {x.charge_unit}</option>)}
                  </select>
                </div>
                <div className="w-24">
                  <label htmlFor={`or-sqty-${idx}`} className="text-xs text-gray-500">Qty</label>
                  <input id={`or-sqty-${idx}`} type="number" min={1} step={1} value={s.quantity} onChange={e => setServices(rs => rs.map((r, j) => j === idx ? { ...r, quantity: e.target.value } : r))} className={field} />
                </div>
                {service?.has_per_sheet && (
                  <label className="flex h-9 items-center gap-1 text-xs text-gray-600">
                    <input type="checkbox" checked={s.duplex} onChange={e => setServices(rs => rs.map((r, j) => j === idx ? { ...r, duplex: e.target.checked } : r))} className="h-3.5 w-3.5 rounded border-gray-300 text-primary-600" /> Duplex
                  </label>
                )}
                <button type="button" aria-label={`Remove service ${idx + 1}`} onClick={() => setServices(rs => rs.filter((_, j) => j !== idx))} className="h-9 text-gray-300 hover:text-red-500"><Trash2 size={14} /></button>
              </div>
            )
          })}
          <button type="button" onClick={() => setServices(rs => [...rs, { service_id: '', quantity: '1', duplex: false }])} className="flex items-center gap-1 text-xs font-medium text-primary-700 hover:underline"><Plus size={12} /> Add service</button>
        </fieldset>

        <div>
          <label htmlFor="or-notes" className="text-xs text-gray-500">Notes</label>
          <input id="or-notes" maxLength={500} value={notes} onChange={e => setNotes(e.target.value)} className={field} />
        </div>
        {error && <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
        <div className="flex items-center justify-between">
          <p className="text-xs text-gray-500">Priced at today's prices. Nothing leaves stock until the order is completed.</p>
          <button type="submit" disabled={mutation.isPending} className="h-9 rounded-md bg-primary-600 px-4 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
            {mutation.isPending ? 'Saving…' : 'Save quotation'}
          </button>
        </div>
      </form>
    </div>
  )
}

/** One order: lines, money, status steps, payments; printable as a quotation or receipt. */
function OrderPanel({ id, onClose }: { id: number; onClose: () => void }) {
  const qc = useQueryClient()
  const { can } = usePermissions()
  const canCancel = can('orders.cancel')
  const { data: order } = useQuery({ queryKey: ['orders', id], queryFn: () => ordersApi.show(id).then(r => r.data.data) })
  const { data: methods } = useQuery({ queryKey: ['payment-methods'], queryFn: () => paymentMethodsApi.list().then(r => r.data.data) })
  const { data: staff } = useQuery({ queryKey: ['users', 'for-orders'], queryFn: () => usersApi.list().then(r => r.data.data), enabled: can('users.manage') })
  const [amount, setAmount] = useState('')
  const [method, setMethod] = useState('')
  const [assignee, setAssignee] = useState<number | ''>('')
  const [reason, setReason] = useState('')
  const [refund, setRefund] = useState('')
  const [error, setError] = useState<string | null>(null)
  const payMethod = method || methods?.[0]?.code || ''

  const done = () => {
    setError(null); setAmount(''); setReason(''); setRefund('')
    void qc.invalidateQueries({ queryKey: ['orders'] })
    void qc.invalidateQueries({ queryKey: ['dashboard'] })
    void qc.invalidateQueries({ queryKey: ['stock'] })
  }
  const act = useMutation({
    mutationFn: (fn: () => Promise<unknown>) => fn(),
    onSuccess: done,
    onError: (err) => setError(apiErrorMessage(err, 'Could not update the order.')),
  })
  if (!order) return null
  const balance = Number(order.balance)
  const payable = ['confirmed', 'in_progress', 'completed', 'delivered'].includes(order.status) && balance > 0
  const cancellable = ['quotation', 'confirmed', 'in_progress'].includes(order.status)

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40" role="dialog" aria-modal="true" aria-label={`Order ${order.id}`}>
      <div className="max-h-[90vh] w-full max-w-2xl space-y-4 overflow-y-auto rounded-2xl bg-white p-6 shadow-xl">
        <div id="order-print" className="space-y-3">
          <div className="flex items-start justify-between">
            <div>
              <h2 className="text-base font-semibold text-gray-900">
                {order.status === 'quotation' ? 'Quotation' : order.status === 'delivered' ? 'Receipt' : 'Order'} #{order.id}
              </h2>
              <p className="text-sm text-gray-600">{order.client_name}{order.client_phone ? ` · ${order.client_phone}` : ''}</p>
              <p className="text-xs text-gray-400">
                {order.location_name}{order.due_date ? ` · collect by ${order.due_date}` : ''}{order.assigned_name ? ` · ${order.assigned_name}` : ''}
              </p>
            </div>
            <span className="flex items-center gap-2">
              {order.overdue && <Badge variant="danger">Overdue</Badge>}
              <Badge variant={statusVariant[order.status]}>{ORDER_STATUS_LABELS[order.status]}</Badge>
              <button type="button" onClick={onClose} aria-label="Close dialog" className="text-gray-400 hover:text-gray-600 print:hidden"><X size={18} /></button>
            </span>
          </div>
          <table className="w-full text-sm">
            <thead className="text-xs text-gray-500"><tr><th className="py-1 text-left">Item</th><th className="py-1 text-right">Qty</th><th className="py-1 text-right">Price</th><th className="py-1 text-right">Total</th></tr></thead>
            <tbody className="divide-y divide-gray-100">
              {order.lines.map(l => (
                <tr key={l.id}>
                  <td className="py-1.5">{l.name}{l.duplex ? ' (duplex)' : ''}</td>
                  <td className="py-1.5 text-right">{Number(l.quantity).toLocaleString('en-US')} {l.unit_label ?? ''}</td>
                  <td className="py-1.5 text-right">{Number(l.unit_price).toLocaleString('en-US')}</td>
                  <td className="py-1.5 text-right">{Number(l.line_total).toLocaleString('en-US')}</td>
                </tr>
              ))}
            </tbody>
          </table>
          <dl className="ml-auto w-56 space-y-1 text-sm">
            <div className="flex justify-between"><dt className="text-gray-500">Total</dt><dd className="font-semibold">{tzs(order.total)}</dd></div>
            <div className="flex justify-between"><dt className="text-gray-500">Paid</dt><dd>{tzs(order.paid)}</dd></div>
            <div className="flex justify-between"><dt className="text-gray-500">Balance</dt><dd className={balance > 0 ? 'font-semibold text-red-600' : ''}>{tzs(order.balance)}</dd></div>
          </dl>
          {order.notes && <p className="text-xs text-gray-500">Notes: {order.notes}</p>}
          {order.ready_sms_error && <p className="text-xs text-amber-700 print:hidden">Ready SMS not sent: {order.ready_sms_error}</p>}
          {order.cancel_reason && <p className="text-xs text-red-600">Cancelled: {order.cancel_reason}</p>}
        </div>

        <div className="flex flex-wrap gap-2 print:hidden">
          {order.status === 'quotation' && <button type="button" onClick={() => act.mutate(() => ordersApi.step(order.id, 'confirm'))} className="h-9 rounded-md bg-primary-600 px-3 text-sm font-medium text-white">Confirm order</button>}
          {order.status === 'confirmed' && (
            <>
              {(staff ?? []).length > 0 && (
                <select aria-label="Assign to" value={assignee} onChange={e => setAssignee(e.target.value === '' ? '' : Number(e.target.value))} className="h-9 rounded-md border border-gray-300 px-2 text-sm">
                  <option value="">Assign to…</option>
                  {(staff ?? []).filter(u => u.is_active).map(u => <option key={u.id} value={u.id}>{u.name}</option>)}
                </select>
              )}
              <button type="button" onClick={() => act.mutate(() => ordersApi.step(order.id, 'start', { assigned_user_id: assignee === '' ? null : assignee }))} className="h-9 rounded-md border border-gray-300 px-3 text-sm font-medium">Start work</button>
            </>
          )}
          {(order.status === 'confirmed' || order.status === 'in_progress') && (
            <button type="button" onClick={() => act.mutate(() => ordersApi.step(order.id, 'complete'))} className="h-9 rounded-md bg-primary-600 px-3 text-sm font-medium text-white">Complete (takes stock)</button>
          )}
          {order.status === 'completed' && <button type="button" onClick={() => act.mutate(() => ordersApi.step(order.id, 'deliver'))} className="h-9 rounded-md bg-primary-600 px-3 text-sm font-medium text-white">Mark delivered</button>}
          <button type="button" onClick={() => window.print()} className="ml-auto flex h-9 items-center gap-1 rounded-md border border-gray-300 px-3 text-sm"><Printer size={14} /> Print</button>
        </div>

        {payable && (
          <div className="flex flex-wrap items-end gap-2 rounded-md border border-gray-200 p-3 print:hidden">
            <div>
              <label htmlFor="op-amount" className="text-xs text-gray-500">Payment (TZS)</label>
              <input id="op-amount" type="number" min={0} max={balance} value={amount} onChange={e => setAmount(e.target.value)} className={field} />
            </div>
            <div>
              <label htmlFor="op-method" className="text-xs text-gray-500">Method</label>
              <select id="op-method" value={payMethod} onChange={e => setMethod(e.target.value)} className={field}>
                {(methods ?? []).map(m => <option key={m.code} value={m.code}>{m.name}</option>)}
              </select>
            </div>
            <button type="button" disabled={!(Number(amount) > 0) || Number(amount) > balance || !payMethod}
              onClick={() => act.mutate(() => ordersApi.pay(order.id, { amount: Number(amount), payment_method: payMethod }))}
              className="h-9 rounded-md bg-primary-600 px-3 text-sm font-medium text-white disabled:opacity-50">Record payment</button>
            <button type="button" onClick={() => setAmount(String(balance))} className="h-9 text-xs text-primary-700 underline">Full balance</button>
          </div>
        )}

        {(order.payments ?? []).length > 0 && (
          <ul aria-label="Payments" className="divide-y divide-gray-100 text-sm">
            {order.payments!.map(p => (
              <li key={p.id} className="flex items-center justify-between py-1.5">
                <span className={p.voided ? 'text-gray-400 line-through' : ''}>{p.paid_on} · {p.kind === 'refund' ? 'Refund' : 'Payment'} · {p.payment_method} · {p.received_by_name}</span>
                <span className="flex items-center gap-2">
                  <span className={p.voided ? 'text-gray-400 line-through' : Number(p.amount) < 0 ? 'text-red-600' : ''}>{tzs(p.amount)}</span>
                  {canCancel && !p.voided && (
                    <button type="button" disabled={!reason.trim()} title="Enter a reason below first"
                      onClick={() => act.mutate(() => ordersApi.voidPayment(order.id, p.id, reason.trim()))}
                      className="text-xs text-red-600 underline disabled:opacity-40 print:hidden">Void</button>
                  )}
                </span>
              </li>
            ))}
          </ul>
        )}

        {(order.sms ?? []).length > 0 && (
          <ul aria-label="SMS" className="space-y-0.5 text-xs text-gray-500 print:hidden">
            {order.sms!.map((m, i) => (
              <li key={i}>
                {m.sent_at?.slice(0, 10)} · {m.kind === 'order_ready' ? 'Ready SMS' : m.automatic ? 'Debt reminder (automatic)' : 'Debt reminder'} · {m.status}{m.error ? ` (${m.error})` : ''}
              </li>
            ))}
          </ul>
        )}

        {canCancel && ['completed', 'delivered'].includes(order.status) && balance > 0 && (
          <button type="button" onClick={() => act.mutate(() => ordersApi.remind(order.id))}
            className="h-9 rounded-md border border-gray-300 px-3 text-sm font-medium print:hidden">Send debt reminder SMS</button>
        )}

        {canCancel && (cancellable || (order.payments ?? []).some(p => !p.voided)) && (
          <div className="space-y-2 rounded-md border border-red-100 bg-red-50/40 p-3 print:hidden">
            <label htmlFor="op-reason" className="text-xs text-gray-600">Reason (to cancel the order or void a payment)</label>
            <input id="op-reason" maxLength={255} value={reason} onChange={e => setReason(e.target.value)} className={field} />
            {cancellable && (
              <div className="flex flex-wrap items-end gap-2">
                {Number(order.paid) > 0 && (
                  <div>
                    <label htmlFor="op-refund" className="text-xs text-gray-600">Refund (of {tzs(order.paid)} paid)</label>
                    <input id="op-refund" type="number" min={0} max={Number(order.paid)} value={refund} onChange={e => setRefund(e.target.value)} className={field} />
                  </div>
                )}
                <button type="button" disabled={!reason.trim() || Number(refund || 0) > Number(order.paid)}
                  onClick={() => act.mutate(() => ordersApi.cancel(order.id, {
                    reason: reason.trim(), ...(Number(refund) > 0 ? { refund_amount: Number(refund), refund_method: payMethod } : {}),
                  }))}
                  className="h-9 rounded-md border border-red-300 px-3 text-sm font-medium text-red-700 disabled:opacity-50">Cancel order</button>
              </div>
            )}
          </div>
        )}
        {error && <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
      </div>
    </div>
  )
}

function OrdersReportView() {
  const qc = useQueryClient()
  const [reminded, setReminded] = useState<Record<number, string>>({})
  const remind = useMutation({
    mutationFn: async (orderIds: number[]) => {
      const results = await Promise.allSettled(orderIds.map(id => ordersApi.remind(id)))
      return results.filter(r => r.status === 'fulfilled').length
    },
    onSuccess: (n, orderIds) => {
      const clientId = data?.debt.find(d => d.order_ids === orderIds)?.client_id
      if (clientId !== undefined) setReminded(r => ({ ...r, [clientId]: n > 0 ? `${n} reminder(s) sent` : 'Not sent (already today, no phone, or no SMS left)' }))
      void qc.invalidateQueries({ queryKey: ['orders'] })
    },
  })
  const today = new Date()
  const [from, setFrom] = useState(iso(new Date(today.getFullYear(), today.getMonth(), 1)))
  const [to, setTo] = useState(iso(today))
  const { data } = useQuery({
    queryKey: ['reports', 'orders', from, to],
    queryFn: () => ordersApi.report({ from, to }).then(r => r.data.data),
    enabled: !!from && !!to && from <= to,
    placeholderData: keepPreviousData,
  })
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3 rounded-xl border border-warm-200 bg-white p-4">
        <div>
          <label htmlFor="ro-from" className="mb-1 block text-xs font-medium text-gray-500">From</label>
          <input id="ro-from" type="date" value={from} max={to} onChange={e => setFrom(e.target.value)} className="h-9 rounded-md border border-gray-300 px-3 text-sm" />
        </div>
        <div>
          <label htmlFor="ro-to" className="mb-1 block text-xs font-medium text-gray-500">To</label>
          <input id="ro-to" type="date" value={to} min={from} onChange={e => setTo(e.target.value)} className="h-9 rounded-md border border-gray-300 px-3 text-sm" />
        </div>
        {data && <p className="ml-auto text-sm text-gray-600">Customer debt now: <span className="font-semibold text-red-600">{tzs(data.debt_total)}</span> · Received in period: {tzs(data.payments_total)}</p>}
      </div>
      {data && (
        <div className="grid gap-4 md:grid-cols-2">
          <section className="rounded-xl border border-warm-200 bg-white p-4">
            <h3 className="text-sm font-semibold text-gray-700">Customer debt</h3>
            {data.debt.length === 0 ? <p className="mt-2 text-sm text-gray-400">No customer owes money.</p> : (
              <ul className="mt-2 divide-y divide-gray-100 text-sm">
                {data.debt.map(d => (
                  <li key={d.client_id} className="flex justify-between py-1.5">
                    <span>{d.client_name}{d.phone ? <span className="text-gray-400"> · {d.phone}</span> : null}</span>
                    <span className="flex items-center gap-3">
                      <span className="tabular-nums">{tzs(d.balance)}{Number(d.overdue) > 0 ? <span className="text-red-600"> ({tzs(d.overdue)} overdue)</span> : null}</span>
                      {reminded[d.client_id]
                        ? <span className="text-xs text-gray-500">{reminded[d.client_id]}</span>
                        : <button type="button" disabled={remind.isPending} onClick={() => remind.mutate(d.order_ids)} aria-label={`Remind ${d.client_name}`} className="text-xs text-primary-700 underline disabled:opacity-50">Remind</button>}
                    </span>
                  </li>
                ))}
              </ul>
            )}
          </section>
          <section className="rounded-xl border border-warm-200 bg-white p-4">
            <h3 className="text-sm font-semibold text-gray-700">Orders taken in the period</h3>
            <ul className="mt-2 divide-y divide-gray-100 text-sm">
              {data.by_status.map(r => <li key={r.status} className="flex justify-between py-1.5"><span>{ORDER_STATUS_LABELS[r.status]} · {r.orders}</span><span className="tabular-nums">{tzs(r.total)}</span></li>)}
            </ul>
            <h3 className="mt-4 text-sm font-semibold text-gray-700">Payments received</h3>
            <ul className="mt-2 divide-y divide-gray-100 text-sm">
              {data.payments.map(p => <li key={p.payment_method} className="flex justify-between py-1.5"><span>{p.name}</span><span className="tabular-nums">{tzs(p.amount)}</span></li>)}
            </ul>
          </section>
        </div>
      )}
    </div>
  )
}

const FILTERS: Array<{ key: 'open' | 'debt' | 'all'; label: string }> = [
  { key: 'open', label: 'Open' }, { key: 'debt', label: 'Owing' }, { key: 'all', label: 'All' },
]

/** Stationery customer orders: quotation → delivery, payments and debt. */
export default function OrdersPage() {
  const canReport = usePermissions().can('orders.cancel')
  const [tab, setTab] = useState<'orders' | 'report'>('orders')
  const [filter, setFilter] = useState<'open' | 'debt' | 'all'>('open')
  const [creating, setCreating] = useState(false)
  const [openId, setOpenId] = useState<number | null>(null)
  const { data: orders, isLoading } = useQuery({
    queryKey: ['orders', 'list', filter],
    queryFn: () => ordersApi.list(filter === 'all' ? undefined : filter).then(r => r.data.data),
  })

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="flex items-center gap-2 text-xl font-bold text-gray-900"><ClipboardList size={20} /> Customer Orders</h1>
          <p className="mt-1 text-sm text-gray-500">Quotation, deposit, job, completion and delivery. Balances left are customer debt.</p>
        </div>
        <button onClick={() => setCreating(true)} className="flex h-9 items-center gap-2 rounded-md bg-primary-600 px-4 text-sm font-medium text-white hover:bg-primary-700"><Plus size={16} /> New order</button>
      </div>
      {canReport && (
        <div role="tablist" className="flex gap-2 border-b border-gray-200">
          {(['orders', 'report'] as const).map(t => (
            <button key={t} role="tab" aria-selected={tab === t} onClick={() => setTab(t)}
              className={`-mb-px border-b-2 px-3 py-2 text-sm ${tab === t ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-gray-500'}`}>
              {t === 'orders' ? 'Orders' : 'Report'}
            </button>
          ))}
        </div>
      )}
      {tab === 'report' ? <OrdersReportView /> : (
        <>
          <div className="flex gap-2">
            {FILTERS.map(f => (
              <button key={f.key} onClick={() => setFilter(f.key)} aria-pressed={filter === f.key}
                className={`h-8 rounded-full border px-3 text-xs ${filter === f.key ? 'border-primary-600 bg-primary-50 text-primary-700' : 'border-gray-200 text-gray-600'}`}>{f.label}</button>
            ))}
          </div>
          <div className="overflow-x-auto rounded-xl border border-warm-200 bg-white">
            <table className="w-full text-sm">
              <thead className="bg-gray-50 text-xs text-gray-500">
                <tr><th className="px-3 py-2 text-left">#</th><th className="px-3 py-2 text-left">Customer</th><th className="px-3 py-2 text-left">Deadline</th><th className="px-3 py-2 text-right">Total</th><th className="px-3 py-2 text-right">Balance</th><th className="px-3 py-2 text-left">Status</th></tr>
              </thead>
              <tbody className="divide-y divide-gray-100">
                {isLoading && <tr><td colSpan={6} className="px-3 py-4 text-gray-400">Loading…</td></tr>}
                {orders && orders.length === 0 && <tr><td colSpan={6} className="px-3 py-6 text-center text-gray-400">No orders here.</td></tr>}
                {orders?.map(o => (
                  <tr key={o.id} onClick={() => setOpenId(o.id)} className="cursor-pointer hover:bg-gray-50">
                    <td className="px-3 py-2"><button type="button" className="text-primary-700 underline" aria-label={`Open order ${o.id}`}>#{o.id}</button></td>
                    <td className="px-3 py-2">{o.client_name}</td>
                    <td className="px-3 py-2">{o.due_date ?? '—'}{o.overdue ? <span className="ml-1 text-xs font-medium text-red-600">overdue</span> : null}</td>
                    <td className="px-3 py-2 text-right tabular-nums">{tzs(o.total)}</td>
                    <td className={`px-3 py-2 text-right tabular-nums ${Number(o.balance) > 0 ? 'text-red-600' : ''}`}>{tzs(o.balance)}</td>
                    <td className="px-3 py-2"><Badge variant={statusVariant[o.status]}>{ORDER_STATUS_LABELS[o.status]}</Badge></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </>
      )}
      {creating && <NewOrderForm onClose={() => setCreating(false)} onCreated={(o) => { setCreating(false); setOpenId(o.id) }} />}
      {openId !== null && <OrderPanel id={openId} onClose={() => setOpenId(null)} />}
    </div>
  )
}
