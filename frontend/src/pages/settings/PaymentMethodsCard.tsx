import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ArrowDown, ArrowUp, Plus } from 'lucide-react'
import {
  PAYMENT_TYPES, PAYMENT_TYPE_LABEL, paymentMethodsApi,
  type BusinessPaymentMethod, type PaymentMethodType,
} from '@/api/paymentMethods'
import Badge from '@/components/ui/Badge'
import { apiErrorMessage } from '@/components/platform/platformUi'

const TYPE_VARIANT: Record<PaymentMethodType, 'info' | 'primary' | 'success'> = {
  mobile_money: 'info',
  bank: 'primary',
  cash: 'success',
}

const control =
  'rounded-md border border-gray-300 h-9 px-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'

type Update = Partial<Pick<BusinessPaymentMethod, 'name' | 'type' | 'is_active' | 'sort_order'>>

function MethodRow({
  method, first, last, onUpdate, onMove, busy,
}: {
  method: BusinessPaymentMethod
  first: boolean
  last: boolean
  onUpdate: (data: Update) => void
  onMove: (dir: -1 | 1) => void
  busy: boolean
}) {
  const [name, setName] = useState(method.name)
  const renamed = name.trim() !== '' && name.trim() !== method.name

  return (
    <li className="flex flex-wrap items-center gap-2 py-2.5">
      <div className="flex flex-col">
        <button type="button" onClick={() => onMove(-1)} disabled={first || busy}
          aria-label={`Move ${method.name} up`} className="text-gray-400 hover:text-gray-700 disabled:opacity-30">
          <ArrowUp size={14} />
        </button>
        <button type="button" onClick={() => onMove(1)} disabled={last || busy}
          aria-label={`Move ${method.name} down`} className="text-gray-400 hover:text-gray-700 disabled:opacity-30">
          <ArrowDown size={14} />
        </button>
      </div>
      <input
        value={name}
        onChange={(e) => setName(e.target.value)}
        aria-label={`Name of ${method.name}`}
        maxLength={60}
        className={`${control} w-40 flex-1 min-w-0`}
      />
      {renamed && (
        <button type="button" onClick={() => onUpdate({ name: name.trim() })} disabled={busy}
          className="rounded-md bg-primary-600 px-3 h-9 text-xs font-medium text-white hover:bg-primary-700 disabled:opacity-50">
          Rename
        </button>
      )}
      <Badge variant={TYPE_VARIANT[method.type]}>{PAYMENT_TYPE_LABEL[method.type]}</Badge>
      <select
        value={method.type}
        onChange={(e) => onUpdate({ type: e.target.value as PaymentMethodType })}
        aria-label={`Type of ${method.name}`}
        disabled={busy}
        className={control}
      >
        {PAYMENT_TYPES.map((t) => <option key={t} value={t}>{PAYMENT_TYPE_LABEL[t]}</option>)}
      </select>
      <button
        type="button"
        role="switch"
        aria-checked={method.is_active}
        aria-label={`${method.name} active`}
        onClick={() => onUpdate({ is_active: !method.is_active })}
        disabled={busy}
        className={`rounded-full px-3 h-7 text-xs font-medium disabled:opacity-50 ${
          method.is_active ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-500'}`}
      >
        {method.is_active ? 'On' : 'Off'}
      </button>
    </li>
  )
}

/** The business's payment methods: add, rename, change type, reorder and switch on or off. */
export default function PaymentMethodsCard() {
  const qc = useQueryClient()
  const [newName, setNewName] = useState('')
  const [newType, setNewType] = useState<PaymentMethodType>('mobile_money')

  const { data: methods = [], isLoading } = useQuery({
    queryKey: ['payment-methods', 'all'],
    queryFn: () => paymentMethodsApi.list(true).then((r) => r.data.data),
  })

  // Sales forms read ['payment-methods']; refresh every list after a change.
  const refresh = () => void qc.invalidateQueries({ queryKey: ['payment-methods'] })

  const update = useMutation({
    mutationFn: ({ id, data }: { id: number; data: Update }) => paymentMethodsApi.update(id, data),
    onSuccess: refresh,
    // payment_method_in_use (type change on a used method) and last_payment_method carry a message.
    onError: (err) => { toast.error(apiErrorMessage(err, 'Could not update the payment method.')); refresh() },
  })

  const move = useMutation({
    mutationFn: async ({ a, b }: { a: BusinessPaymentMethod; b: BusinessPaymentMethod }) => {
      // Swap the two positions; equal sort orders fall back to the list position.
      const ia = methods.indexOf(a)
      const ib = methods.indexOf(b)
      const oa = a.sort_order === b.sort_order ? ib : b.sort_order
      const ob = a.sort_order === b.sort_order ? ia : a.sort_order
      await paymentMethodsApi.update(a.id, { sort_order: oa })
      await paymentMethodsApi.update(b.id, { sort_order: ob })
    },
    onSettled: refresh,
    onError: (err) => toast.error(apiErrorMessage(err, 'Could not reorder the payment methods.')),
  })

  const create = useMutation({
    mutationFn: () => paymentMethodsApi.create({ name: newName.trim(), type: newType }),
    onSuccess: () => { setNewName(''); refresh(); toast.success('Payment method added.') },
    onError: (err) => toast.error(apiErrorMessage(err, 'Could not add the payment method.')),
  })

  const busy = update.isPending || move.isPending

  return (
    <section className="space-y-4 rounded-2xl border border-warm-200 bg-white p-6">
      <div>
        <h2 className="text-sm font-semibold text-gray-900">Payment methods</h2>
        <p className="text-xs text-gray-500">
          What sellers can choose on a sale, in this order. A method that already has sales keeps its type; switch it off instead.
        </p>
      </div>

      {isLoading ? (
        <p className="text-sm text-gray-400">Loading…</p>
      ) : (
        <ul className="divide-y divide-gray-100" aria-label="Payment methods">
          {methods.map((m, i) => (
            <MethodRow
              key={`${m.id}-${m.name}`}
              method={m}
              first={i === 0}
              last={i === methods.length - 1}
              busy={busy}
              onUpdate={(data) => update.mutate({ id: m.id, data })}
              onMove={(dir) => {
                const other = methods[i + dir]
                if (other) move.mutate({ a: m, b: other })
              }}
            />
          ))}
        </ul>
      )}

      <form
        onSubmit={(e) => { e.preventDefault(); if (newName.trim()) create.mutate() }}
        className="flex flex-wrap items-center gap-2 border-t border-gray-100 pt-4"
      >
        <input
          value={newName}
          onChange={(e) => setNewName(e.target.value)}
          placeholder="New method, e.g. M-Pesa"
          aria-label="New payment method name"
          maxLength={60}
          className={`${control} flex-1 min-w-0`}
        />
        <select value={newType} onChange={(e) => setNewType(e.target.value as PaymentMethodType)}
          aria-label="New payment method type" className={control}>
          {PAYMENT_TYPES.map((t) => <option key={t} value={t}>{PAYMENT_TYPE_LABEL[t]}</option>)}
        </select>
        <button type="submit" disabled={create.isPending || newName.trim() === ''}
          className="inline-flex items-center gap-1 rounded-md bg-primary-600 px-3 h-9 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
          <Plus size={14} /> Add method
        </button>
      </form>
    </section>
  )
}
