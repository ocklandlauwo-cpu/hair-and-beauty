import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { fleetApi, type FleetDocument, type FleetDocumentOwner } from '@/api/fleet'
import { Field, Modal, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'

const KINDS: Record<FleetDocumentOwner, Array<{ value: string; label: string }>> = {
  vehicle: [
    { value: 'photo', label: 'Photo' },
    { value: 'registration_card', label: 'Registration card' },
    { value: 'insurance', label: 'Insurance' },
    { value: 'other', label: 'Other' },
  ],
  driver: [
    { value: 'licence', label: 'Licence' },
    { value: 'national_id', label: 'National ID' },
    { value: 'photo', label: 'Photo' },
    { value: 'other', label: 'Other' },
  ],
  guarantor: [
    { value: 'licence', label: 'Licence' },
    { value: 'national_id', label: 'National ID' },
    { value: 'photo', label: 'Photo' },
    { value: 'other', label: 'Other' },
  ],
  agreement: [
    { value: 'signed_contract', label: 'Signed contract' },
    { value: 'other', label: 'Other' },
  ],
  contract: [
    { value: 'signed_contract', label: 'Signed contract' },
    { value: 'other', label: 'Other' },
  ],
}

const MAX_BYTES = 5 * 1024 * 1024
const ALLOWED = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']

const EXT_MIME: Record<string, string> = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp', pdf: 'application/pdf' }

/** The browser leaves File.type empty for some files (e.g. on Windows); fall back to the extension. */
function fileMime(f: File): string {
  if (f.type) return f.type
  return EXT_MIME[f.name.split('.').pop()?.toLowerCase() ?? ''] ?? ''
}

function kindLabel(owner: FleetDocumentOwner, kind: string): string {
  return KINDS[owner].find(k => k.value === kind)?.label ?? kind
}

function sizeLabel(bytes: number): string {
  return bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`
}

/** Fetches a document with the auth header and hands back an object URL (documents are never public links). */
function useBlobUrl(id: number, enabled: boolean): string | null {
  const [url, setUrl] = useState<string | null>(null)
  useEffect(() => {
    if (!enabled) return
    let revoked = false
    let created: string | null = null
    fleetApi.fetchDocumentFile(id)
      .then(r => {
        if (revoked) return
        created = URL.createObjectURL(r.data)
        setUrl(created)
      })
      .catch(() => {})
    return () => {
      revoked = true
      if (created) URL.revokeObjectURL(created)
    }
  }, [id, enabled])
  return url
}

function Thumb({ doc }: { doc: FleetDocument }) {
  const isImage = doc.mime.startsWith('image/')
  const url = useBlobUrl(doc.id, isImage)
  if (!isImage) return <div className="flex h-12 w-12 items-center justify-center rounded bg-warm-100 text-xs font-semibold text-gray-500">PDF</div>
  return url
    ? <img src={url} alt={doc.original_name} className="h-12 w-12 rounded object-cover" />
    : <div className="h-12 w-12 rounded bg-warm-100" />
}

export default function DocumentsPanel({ ownerType, ownerId, canEdit, onChange }: {
  ownerType: FleetDocumentOwner
  ownerId: number
  canEdit: boolean
  /** Called after an upload or a delete (e.g. so a contract version's signed state refreshes). */
  onChange?: () => void
}) {
  const qc = useQueryClient()
  const key = ['fleet-documents', ownerType, ownerId]
  const kinds = KINDS[ownerType]
  const [kind, setKind] = useState(kinds[0].value)
  const [file, setFile] = useState<File | null>(null)
  const [fileKey, setFileKey] = useState(0)
  const [error, setError] = useState<string | null>(null)
  const [confirm, setConfirm] = useState<FleetDocument | null>(null)

  const { data: docs, isLoading } = useQuery({
    queryKey: key,
    queryFn: () => fleetApi.listDocuments(ownerType, ownerId).then(r => r.data.data),
  })

  const upload = useMutation({
    mutationFn: () => fleetApi.uploadDocument({ owner_type: ownerType, owner_id: ownerId, kind, file: file! }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: key })
      onChange?.()
      setFile(null)
      setFileKey(k => k + 1)
      setError(null)
      toast.success('Document uploaded.')
    },
    onError: err => setError(apiErrorMessage(err, 'Could not upload the document.')),
  })

  const remove = useMutation({
    mutationFn: (id: number) => fleetApi.deleteDocument(id),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: key })
      onChange?.()
      setConfirm(null)
      toast.success('Document deleted.')
    },
    onError: err => toast.error(apiErrorMessage(err, 'Could not delete the document.')),
  })

  const pick = (f: File | null) => {
    setError(null)
    if (f && !ALLOWED.includes(fileMime(f))) { setError('Use a JPG, PNG, WebP or PDF file.'); setFile(null); return }
    if (f && f.size > MAX_BYTES) { setError('The file must be 5 MB or smaller.'); setFile(null); return }
    setFile(f)
  }

  const open = async (doc: FleetDocument) => {
    try {
      const r = await fleetApi.fetchDocumentFile(doc.id)
      const url = URL.createObjectURL(r.data)
      window.open(url, '_blank', 'noopener')
      setTimeout(() => URL.revokeObjectURL(url), 60_000)
    } catch (err) {
      toast.error(apiErrorMessage(err, 'Could not open the document.'))
    }
  }

  return (
    <section className="space-y-3 rounded-2xl border border-warm-200 bg-white p-4">
      <h2 className="text-sm font-semibold text-gray-900">Documents</h2>

      {canEdit && (
        <div className="flex flex-wrap items-end gap-3">
          <Field id={`doc-kind-${ownerType}-${ownerId}`} label="Document type">
            <select id={`doc-kind-${ownerType}-${ownerId}`} value={kind} onChange={e => setKind(e.target.value)} className={inputClass}>
              {kinds.map(k => <option key={k.value} value={k.value}>{k.label}</option>)}
            </select>
          </Field>
          <Field id={`doc-file-${ownerType}-${ownerId}`} label="File">
            <input
              key={fileKey}
              id={`doc-file-${ownerType}-${ownerId}`}
              type="file"
              accept=".jpg,.jpeg,.png,.webp,.pdf"
              onChange={e => pick(e.target.files?.[0] ?? null)}
              className="block text-sm"
            />
          </Field>
          <button type="button" disabled={!file || upload.isPending} onClick={() => upload.mutate()} className={primaryButton}>
            {upload.isPending ? 'Uploading…' : 'Upload'}
          </button>
        </div>
      )}
      {error && <p role="alert" className="text-xs text-red-600">{error}</p>}

      {isLoading ? (
        <p className="text-sm text-gray-400">Loading…</p>
      ) : !docs || docs.length === 0 ? (
        <p className="text-sm text-gray-400">No documents yet.</p>
      ) : (
        <ul className="divide-y divide-warm-100">
          {docs.map(doc => (
            <li key={doc.id} className="flex items-center gap-3 py-2">
              <Thumb doc={doc} />
              <div className="min-w-0 flex-1">
                <button type="button" onClick={() => open(doc)} className="block max-w-full truncate text-left text-sm font-medium text-primary-700 hover:underline">
                  {doc.original_name}
                </button>
                <p className="text-xs text-gray-500">{kindLabel(ownerType, doc.kind)} · {sizeLabel(doc.size_bytes)}</p>
              </div>
              {canEdit && (
                <button type="button" onClick={() => setConfirm(doc)} className="text-xs font-medium text-red-600 hover:underline">Delete</button>
              )}
            </li>
          ))}
        </ul>
      )}

      {confirm && (
        <Modal title="Delete document" onClose={() => setConfirm(null)}>
          <p className="text-sm text-gray-700">Delete {confirm.original_name}? This cannot be undone.</p>
          <div className="mt-4 flex justify-end gap-2">
            <button type="button" onClick={() => setConfirm(null)} className={secondaryButton}>Cancel</button>
            <button type="button" disabled={remove.isPending} onClick={() => remove.mutate(confirm.id)} className="rounded-xl bg-red-600 px-4 h-10 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50">
              Confirm delete
            </button>
          </div>
        </Modal>
      )}
    </section>
  )
}
