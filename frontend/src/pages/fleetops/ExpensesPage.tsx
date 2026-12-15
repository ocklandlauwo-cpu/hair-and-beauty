import { useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Plus } from 'lucide-react'
import DataTable from '@/components/ui/DataTable'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'
import { paymentMethodsApi } from '@/api/paymentMethods'
import { darToday, fieldErrorsOf, fmtMoney } from '@/api/rent'
import { EXPENSE_CATEGORIES, categoryLabel, fleetOpsApi, type ExpenseCategory, type ExpenseRow } from '@/api/fleetOps'
import ReasonDialog from '@/pages/rent/ReasonDialog'
import { VehicleOptions, useAllVehicles, vehicleParam } from './shared'

function AddExpenseDialog({ defaultVehicle, onClose }: { defaultVehicle: string; onClose: () => void }) {
  const qc = useQueryClient()
  const today = darToday()
  const { data: vehicles } = useAllVehicles()
  const { data: methods } = useQuery({
    queryKey: ['payment-methods'],
    queryFn: () => paymentMethodsApi.list().then(r => r.data.data),
    staleTime: 5 * 60_000,
  })
  const [vehicleId, setVehicleId] = useState(defaultVehicle)
  const [category, setCategory] = useState<ExpenseCategory | ''>('')
  const [amount, setAmount] = useState('')
  const [spentOn, setSpentOn] = useState(today)
  const [borneBy, setBorneBy] = useState<'business' | 'driver'>('business')
  const [method, setMethod] = useState('')
  const [reference, setReference] = useState('')
  const [description, setDescription] = useState('')
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [error, setError] = useState<string | null>(null)

  const save = useMutation({
    mutationFn: () => fleetOpsApi.createExpense({
      vehicle_id: vehicleId ? Number(vehicleId) : null, category: category as ExpenseCategory, amount: Number(amount),
      spent_on: spentOn, borne_by: borneBy, payment_method: method || null, reference: reference.trim() || null, description: description.trim(),
    }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['vehicle-expenses'] })
      toast.success('Expense recorded.')
      onClose()
    },
    onError: err => {
      const fe = fieldErrorsOf(err)
      if (fe) { setErrors(fe); setError(null) } else setError(apiErrorMessage(err, 'Could not record the expense.'))
    },
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    const errs: Record<string, string> = {}
    if (!category) errs.category = 'Choose a category.'
    const n = Number(amount)
    if (amount.trim() === '' || !Number.isFinite(n) || n <= 0) errs.amount = 'Enter an amount above 0.'
    if (!spentOn || spentOn > today) errs.spent_on = 'The date cannot be in the future.'
    if (!description.trim()) errs.description = 'Say what it was for.'
    setErrors(errs)
    if (Object.keys(errs).length === 0) save.mutate()
  }

  return (
    <Modal title="Add expense" onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Field id="ex-vehicle" label="Vehicle" error={errors.vehicle_id}>
            <select id="ex-vehicle" value={vehicleId} onChange={e => setVehicleId(e.target.value)} className={inputClass}>
              <option value="">Whole business</option>
              <VehicleOptions vehicles={vehicles} />
            </select>
          </Field>
          <Field id="ex-category" label="Category" error={errors.category}>
            <select id="ex-category" value={category} onChange={e => setCategory(e.target.value as ExpenseCategory)} className={inputClass}>
              <option value="">Select…</option>
              {EXPENSE_CATEGORIES.map(c => <option key={c.value} value={c.value}>{c.label}</option>)}
            </select>
          </Field>
          <Field id="ex-amount" label="Amount (TZS)" error={errors.amount}>
            <input id="ex-amount" type="number" min="0" step="1" inputMode="numeric" value={amount} onChange={e => setAmount(e.target.value)} className={inputClass} />
          </Field>
          <Field id="ex-date" label="Date" error={errors.spent_on}>
            <input id="ex-date" type="date" value={spentOn} max={today} onChange={e => setSpentOn(e.target.value)} className={inputClass} />
          </Field>
          <Field id="ex-borne" label="Paid for by">
            <select id="ex-borne" value={borneBy} onChange={e => setBorneBy(e.target.value as 'business' | 'driver')} className={inputClass}>
              <option value="business">The business</option>
              <option value="driver">The driver</option>
            </select>
          </Field>
          <Field id="ex-method" label="Payment method (optional)" error={errors.payment_method}>
            <select id="ex-method" value={method} onChange={e => setMethod(e.target.value)} className={inputClass}>
              <option value="">—</option>
              {(methods ?? []).filter(m => m.is_active).map(m => <option key={m.code} value={m.code}>{m.name}</option>)}
            </select>
          </Field>
        </div>
        <Field id="ex-reference" label="Reference (optional)" error={errors.reference}>
          <input id="ex-reference" value={reference} maxLength={100} onChange={e => setReference(e.target.value)} className={inputClass} />
        </Field>
        <Field id="ex-description" label="Description" error={errors.description}>
          <textarea id="ex-description" rows={2} maxLength={500} value={description} onChange={e => setDescription(e.target.value)} className={inputClass} />
        </Field>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={secondaryButton}>Cancel</button>
          <button type="submit" disabled={save.isPending} className={primaryButton}>Add expense</button>
        </div>
      </form>
    </Modal>
  )
}

/** Vehicle V5: money spent on vehicles and on the business, with totals by category. */
export default function ExpensesPage() {
  const [search] = useSearchParams()
  const { can } = usePermissions()
  const canRecord = can('fleet.expenses')
  const today = darToday()
  const { data: vehicles } = useAllVehicles()
  const [vehicleId, setVehicleId] = useState(() => vehicleParam(search))
  const [category, setCategory] = useState('')
  const [from, setFrom] = useState(today.slice(0, 8) + '01')
  const [to, setTo] = useState(today)
  const [page, setPage] = useState(1)
  const [adding, setAdding] = useState(false)
  const [voiding, setVoiding] = useState<ExpenseRow | null>(null)

  const params = {
    ...(vehicleId ? { vehicle_id: Number(vehicleId) } : {}),
    ...(category ? { category } : {}),
    ...(from ? { from } : {}),
    ...(to ? { to } : {}),
    page,
  }
  const { data, isLoading } = useQuery({
    queryKey: ['vehicle-expenses', params],
    queryFn: () => fleetOpsApi.listExpenses(params).then(r => r.data),
  })

  const columns = [
    { key: 'date', header: 'Date', render: (e: ExpenseRow) => e.spent_on },
    { key: 'vehicle', header: 'Vehicle', render: (e: ExpenseRow) => e.vehicle?.plate_number ?? <span className="text-gray-500">Whole business</span> },
    { key: 'category', header: 'Category', render: (e: ExpenseRow) => categoryLabel(e.category) },
    { key: 'description', header: 'Description', render: (e: ExpenseRow) => e.description },
    { key: 'borne', header: 'Paid for by', render: (e: ExpenseRow) => (e.borne_by === 'driver' ? `Driver${e.driver ? ` (${e.driver.full_name})` : ''}` : 'Business') },
    { key: 'amount', header: 'Amount', className: 'text-right', render: (e: ExpenseRow) => fmtMoney(e.amount) },
    ...(canRecord
      ? [{ key: 'actions', header: '', render: (e: ExpenseRow) => <button type="button" onClick={() => setVoiding(e)} className={secondaryButton}>Void</button> }]
      : []),
  ]

  const top = (data?.totals.by_category ?? []).slice(0, 3)

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold text-gray-900">Expenses</h1>
        {canRecord && (
          <button type="button" onClick={() => setAdding(true)} className="flex items-center gap-2 rounded-xl bg-primary-600 px-4 h-10 text-sm font-semibold text-white hover:bg-primary-700">
            <Plus size={16} /> Add expense
          </button>
        )}
      </div>

      <div className="flex flex-wrap items-end gap-3">
        <select aria-label="Vehicle" value={vehicleId} onChange={e => { setVehicleId(e.target.value); setPage(1) }} className={`${inputClass} w-44`}>
          <option value="">All vehicles</option>
          <VehicleOptions vehicles={vehicles} />
        </select>
        <select aria-label="Category" value={category} onChange={e => { setCategory(e.target.value); setPage(1) }} className={`${inputClass} w-44`}>
          <option value="">All categories</option>
          {EXPENSE_CATEGORIES.map(c => <option key={c.value} value={c.value}>{c.label}</option>)}
        </select>
        <label className="text-sm text-gray-700">From
          <input type="date" aria-label="From" value={from} onChange={e => { setFrom(e.target.value); setPage(1) }} className={`${inputClass} ml-2 w-40`} />
        </label>
        <label className="text-sm text-gray-700">To
          <input type="date" aria-label="To" value={to} onChange={e => { setTo(e.target.value); setPage(1) }} className={`${inputClass} ml-2 w-40`} />
        </label>
      </div>

      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <div className="rounded-2xl border border-warm-200 bg-white p-4">
          <p className="text-xs text-gray-500">Total spent</p>
          <p className="mt-1 text-lg font-semibold text-gray-900">{fmtMoney(data?.totals.amount ?? 0)}</p>
        </div>
        {top.map(c => (
          <div key={c.category} className="rounded-2xl border border-warm-200 bg-white p-4">
            <p className="text-xs text-gray-500">{categoryLabel(c.category)} ({c.count})</p>
            <p className="mt-1 text-lg font-semibold text-gray-900">{fmtMoney(c.amount)}</p>
          </div>
        ))}
      </div>

      <DataTable columns={columns} data={data?.data ?? []} isLoading={isLoading} emptyMessage="No expenses in this period." />
      {data && data.meta.last_page > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm text-gray-600">
          <button type="button" disabled={page <= 1} onClick={() => setPage(p => p - 1)} className={secondaryButton}>Previous</button>
          <span>Page {data.meta.current_page} of {data.meta.last_page}</span>
          <button type="button" disabled={page >= data.meta.last_page} onClick={() => setPage(p => p + 1)} className={secondaryButton}>Next</button>
        </div>
      )}

      {adding && <AddExpenseDialog defaultVehicle={vehicleId} onClose={() => setAdding(false)} />}
      {voiding && (
        <ReasonDialog
          title="Void expense" label="Reason" confirmLabel="Void expense" danger invalidate={['vehicle-expenses']}
          description={`${fmtMoney(voiding.amount)} on ${voiding.spent_on}: ${voiding.description}. It stays on record, marked as void.`}
          emptyError="Say why this expense is being voided." successMessage="Expense voided."
          submit={reason => fleetOpsApi.voidExpense(voiding.id, reason)}
          onClose={() => setVoiding(null)}
        />
      )}
    </div>
  )
}
