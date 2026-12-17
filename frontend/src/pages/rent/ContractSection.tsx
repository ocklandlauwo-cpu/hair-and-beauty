import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { rentApi, type ContractVersion, type ContractVersionSummary, type RentAgreementDetail } from '@/api/rent'
import Badge from '@/components/ui/Badge'
import DocumentsPanel from '@/components/fleet/DocumentsPanel'
import { apiErrorMessage, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'
import { openPdf } from './paymentUi'

/** The contract's state for the agreement header and this section. */
export function contractStatus(c: ContractVersionSummary | null | undefined): { label: string; variant: 'default' | 'warning' | 'info' | 'success' } {
  if (!c) return { label: 'Contract not issued', variant: 'default' }
  if (c.status === 'approved') return { label: `Contract v${c.version} approved`, variant: 'success' }
  if (!c.signed) return { label: `Contract v${c.version}: awaiting signed copy`, variant: 'warning' }
  return { label: `Contract v${c.version}: awaiting approval`, variant: 'info' }
}

const when = (iso: string | null) => (iso ? iso.slice(0, 10) : '—')

/** FR-06: preview, issue numbered versions, upload each version's signed copy, owner approval. */
export default function ContractSection({ agreement }: { agreement: RentAgreementDetail }) {
  const qc = useQueryClient()
  const { can } = usePermissions()
  const canSee = can('fleet.view')
  const canIssue = can('rent.manage') && canSee && agreement.status !== 'completed' && agreement.status !== 'cancelled'
  const canApprove = can('contracts.approve')
  const [confirmIssue, setConfirmIssue] = useState(false)

  const versions = useQuery({
    queryKey: ['rent', 'contracts', agreement.id],
    queryFn: () => rentApi.listContracts(agreement.id).then(r => r.data.data),
  })
  const refresh = () => {
    void qc.invalidateQueries({ queryKey: ['rent', 'contracts', agreement.id] })
    void qc.invalidateQueries({ queryKey: ['rent', 'agreement', agreement.id] })
    void qc.invalidateQueries({ queryKey: ['rent'] })
  }

  const issue = useMutation({
    mutationFn: () => rentApi.issueContract(agreement.id),
    onSuccess: r => { setConfirmIssue(false); refresh(); toast.success(`Contract version ${r.data.data.version} issued. Print it, have it signed, then upload the signed copy.`) },
    onError: err => toast.error(apiErrorMessage(err, 'Could not issue the contract.')),
  })
  const approve = useMutation({
    mutationFn: (id: number) => rentApi.approveContract(id),
    onSuccess: r => { refresh(); toast.success(`Contract version ${r.data.data.version} approved.`) },
    onError: err => toast.error(apiErrorMessage(err, 'Could not approve the contract.')),
  })

  const list = versions.data ?? []
  const latest: ContractVersion | undefined = list[0]
  const status = contractStatus(latest ?? agreement.contract_version)

  return (
    <section className="space-y-3 rounded-2xl border border-warm-200 bg-white p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex items-center gap-2">
          <h2 className="text-sm font-semibold text-gray-900">Contract</h2>
          <Badge variant={status.variant}>{status.label}</Badge>
        </div>
        <div className="flex flex-wrap gap-2">
          {canSee && (
            <button type="button" className={secondaryButton} onClick={() => void openPdf(() => rentApi.contractPdf(agreement.id), 'Could not open the preview.')}>
              Preview PDF
            </button>
          )}
          {canIssue && !confirmIssue && (
            <button type="button" className={primaryButton} onClick={() => setConfirmIssue(true)}>
              {latest ? 'Issue new version' : 'Issue contract'}
            </button>
          )}
        </div>
      </div>

      {confirmIssue && (
        <div className="space-y-2 rounded-xl bg-warm-50 p-3 text-sm text-gray-700">
          <p>
            This freezes today's details, rent and contract terms as version {(latest?.version ?? 0) + 1}.
            {latest ? ` Version ${latest.version} becomes superseded.` : ''} Issued versions cannot be changed.
          </p>
          <div className="flex gap-2">
            <button type="button" className={secondaryButton} onClick={() => setConfirmIssue(false)}>Cancel</button>
            <button type="button" className={primaryButton} disabled={issue.isPending} onClick={() => issue.mutate()}>
              {issue.isPending ? 'Issuing…' : `Issue version ${(latest?.version ?? 0) + 1}`}
            </button>
          </div>
        </div>
      )}

      {versions.isError && <p className="text-sm text-red-600">Could not load the contract versions.</p>}
      {!versions.isLoading && list.length === 0 && (
        <p className="text-sm text-gray-500">No contract issued yet. Preview it, then issue it to print and sign.</p>
      )}

      {latest && (
        <div className="space-y-2 rounded-xl border border-warm-200 p-3">
          <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
            <span>
              <span className="font-semibold text-gray-900">Version {latest.version}</span>
              <span className="text-gray-500"> · issued {when(latest.issued_at)}{latest.issued_by ? ` by ${latest.issued_by}` : ''}</span>
              {latest.status === 'approved' && <span className="text-green-700"> · approved {when(latest.approved_at)}{latest.approved_by ? ` by ${latest.approved_by}` : ''}</span>}
            </span>
            <span className="flex gap-2">
              {canSee && (
                <button type="button" className={secondaryButton} onClick={() => void openPdf(() => rentApi.contractVersionPdf(latest.id), 'Could not open the contract.')}>
                  PDF
                </button>
              )}
              {canApprove && latest.status === 'issued' && (
                <button
                  type="button"
                  className={primaryButton}
                  disabled={!latest.signed || approve.isPending}
                  title={latest.signed ? undefined : 'Upload the signed copy first'}
                  onClick={() => approve.mutate(latest.id)}
                >
                  Approve
                </button>
              )}
            </span>
          </div>
          {canSee && can('rent.view') && (
            <DocumentsPanel ownerType="contract" ownerId={latest.id} canEdit={can('rent.manage') && latest.status === 'issued'} onChange={refresh} />
          )}
        </div>
      )}

      {list.length > 1 && (
        <div>
          <p className="mb-1 text-xs font-medium text-gray-500">Earlier versions</p>
          <ul className="divide-y divide-gray-100 text-sm">
            {list.slice(1).map(v => (
              <li key={v.id} className="flex flex-wrap items-center justify-between gap-2 py-1.5">
                <span className="text-gray-700">
                  Version {v.version} · issued {when(v.issued_at)}
                  {v.approved_at ? ` · approved ${when(v.approved_at)}` : ''} · {v.signed ? 'signed copy kept' : 'no signed copy'} · <span className="text-gray-400">superseded</span>
                </span>
                {canSee && (
                  <button type="button" className="text-primary-700 hover:underline" onClick={() => void openPdf(() => rentApi.contractVersionPdf(v.id), 'Could not open the contract.')}>
                    PDF
                  </button>
                )}
              </li>
            ))}
          </ul>
        </div>
      )}
    </section>
  )
}
