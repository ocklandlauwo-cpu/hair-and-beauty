import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Pencil, Plus, Trash2, X } from 'lucide-react'
import { suppliersApi, type Supplier } from '@/api/suppliers'
import DataTable from '@/components/ui/DataTable'
import Badge from '@/components/ui/Badge'
import { apiErrorMessage } from '@/lib/utils'

const input = 'mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'

/** Add or edit a supplier: name, contact number, location, active. */
function SupplierModal({ supplier, onClose }: { supplier: Supplier | null; onClose: () => void }) {
  const qc = useQueryClient()
  const [name, setName] = useState(supplier?.name ?? '')
  const [phone, setPhone] = useState(supplier?.contact_phone ?? '')
  const [location, setLocation] = useState(supplier?.location ?? '')
  const [isActive, setIsActive] = useState(supplier?.is_active ?? true)
  const [error, setError] = useState<string | null>(null)

  const mutation = useMutation({
    mutationFn: () => {
      const payload = { name: name.trim(), contact_phone: phone.trim() || null, location: location.trim() || null, is_active: isActive }
      return supplier ? suppliersApi.update(supplier.id, payload) : suppliersApi.create(payload)
    },
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ['suppliers'] }); onClose() },
    onError: (err) => setError(apiErrorMessage(err, 'Could not save the supplier.')),
  })

  const submit = (e: React.FormEvent) => {
    e.preventDefault()
    if (!name.trim()) { setError('Enter the supplier name.'); return }
    setError(null)
    mutation.mutate()
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40" role="dialog" aria-modal="true" aria-label={supplier ? 'Edit supplier' : 'Add supplier'}>
      <form onSubmit={submit} className="w-full max-w-md space-y-4 rounded-2xl bg-white p-6 shadow-xl">
        <div className="flex items-center justify-between">
          <h2 className="text-base font-semibold text-gray-900">{supplier ? 'Edit supplier' : 'Add supplier'}</h2>
          <button type="button" onClick={onClose} aria-label="Close dialog" className="text-gray-400 hover:text-gray-600"><X size={18} /></button>
        </div>
        <div>
          <label htmlFor="sp-name" className="block text-sm font-medium text-gray-700">Name of supplier</label>
          <input id="sp-name" maxLength={150} value={name} onChange={e => setName(e.target.value)} className={input} />
        </div>
        <div>
          <label htmlFor="sp-phone" className="block text-sm font-medium text-gray-700">Contact no. (optional)</label>
          <input id="sp-phone" type="tel" maxLength={30} placeholder="e.g. 0754 123 456" value={phone} onChange={e => setPhone(e.target.value)} className={input} />
        </div>
        <div>
          <label htmlFor="sp-location" className="block text-sm font-medium text-gray-700">Location (optional)</label>
          <input id="sp-location" maxLength={150} placeholder="e.g. Kariakoo, Dar es Salaam" value={location} onChange={e => setLocation(e.target.value)} className={input} />
        </div>
        <label className="flex items-center gap-2 text-sm text-gray-700">
          <input type="checkbox" checked={isActive} onChange={e => setIsActive(e.target.checked)} className="h-4 w-4 rounded border-gray-300 text-primary-600" />
          Active (shown when recording a purchase)
        </label>
        {error && <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p>}
        <div className="flex justify-end gap-3">
          <button type="button" onClick={onClose} className="h-10 px-4 text-sm text-gray-600 hover:text-gray-800">Cancel</button>
          <button type="submit" disabled={mutation.isPending} className="h-10 rounded-md bg-primary-600 px-4 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50">
            {mutation.isPending ? 'Saving…' : supplier ? 'Save changes' : 'Add supplier'}
          </button>
        </div>
      </form>
    </div>
  )
}

/** Settings → Suppliers: the list used on the purchase form. */
export default function SuppliersPage() {
  const qc = useQueryClient()
  const [editing, setEditing] = useState<Supplier | null | 'new'>(null)
  const [confirmDelete, setConfirmDelete] = useState<number | null>(null)
  const [deleteError, setDeleteError] = useState<string | null>(null)
  const { data, isLoading } = useQuery({ queryKey: ['suppliers', 'all'], queryFn: () => suppliersApi.list().then(r => r.data.data) })

  const remove = useMutation({
    mutationFn: (id: number) => suppliersApi.delete(id),
    onSuccess: () => { void qc.invalidateQueries({ queryKey: ['suppliers'] }); setConfirmDelete(null); setDeleteError(null) },
    onError: (err) => { setConfirmDelete(null); setDeleteError(apiErrorMessage(err, 'Could not delete the supplier.')) },
  })

  const columns = [
    { key: 'name', header: 'Supplier' },
    { key: 'contact_phone', header: 'Contact no.', render: (s: Supplier) => s.contact_phone ?? <span className="text-gray-400">—</span> },
    { key: 'location', header: 'Location', render: (s: Supplier) => s.location ?? <span className="text-gray-400">—</span> },
    { key: 'purchases_count', header: 'Purchases', render: (s: Supplier) => s.purchases_count ?? 0 },
    { key: 'is_active', header: 'Status', render: (s: Supplier) => <Badge variant={s.is_active ? 'success' : 'default'}>{s.is_active ? 'Active' : 'Inactive'}</Badge> },
    {
      key: 'actions', header: '',
      render: (s: Supplier) => (
        <div className="flex items-center gap-3">
          <button onClick={() => setEditing(s)} aria-label={`Edit ${s.name}`} className="flex items-center gap-1 text-xs text-primary-600 hover:underline"><Pencil size={12} /> Edit</button>
          {confirmDelete === s.id ? (
            <span className="flex items-center gap-2">
              <button onClick={() => remove.mutate(s.id)} disabled={remove.isPending} className="rounded bg-red-600 px-2 py-0.5 text-xs font-medium text-white hover:bg-red-700 disabled:opacity-50">Confirm</button>
              <button onClick={() => setConfirmDelete(null)} className="text-xs text-gray-500 hover:text-gray-700">Cancel</button>
            </span>
          ) : (
            <button onClick={() => { setConfirmDelete(s.id); setDeleteError(null) }} aria-label={`Delete ${s.name}`} className="flex items-center gap-1 text-xs text-red-500 hover:underline"><Trash2 size={12} /> Delete</button>
          )}
        </div>
      ),
    },
  ]

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-gray-900">Suppliers</h1>
          <p className="text-sm text-gray-500">Active suppliers appear in the Supplier list when recording a purchase.</p>
        </div>
        <button onClick={() => setEditing('new')} className="flex h-9 items-center gap-2 rounded-md bg-primary-600 px-4 text-sm font-medium text-white hover:bg-primary-700">
          <Plus size={16} /> Add supplier
        </button>
      </div>
      {deleteError && <p role="alert" className="rounded-md bg-red-50 px-3 py-2 text-sm text-red-700">{deleteError}</p>}
      <DataTable columns={columns} data={data ?? []} isLoading={isLoading} emptyMessage="No suppliers yet. Add the suppliers you buy from." />
      {editing !== null && <SupplierModal supplier={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
    </div>
  )
}
