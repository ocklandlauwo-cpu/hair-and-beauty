import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { rentApi, type ContractVersion, type RentAgreementDetail } from '@/api/rent'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import ContractSection, { contractStatus } from './ContractSection'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))
vi.mock('@/api/rent', async (orig) => ({
  ...(await orig<typeof import('@/api/rent')>()),
  rentApi: { listContracts: vi.fn(), issueContract: vi.fn(), approveContract: vi.fn(), contractPdf: vi.fn(), contractVersionPdf: vi.fn() },
}))
vi.mock('@/api/fleet', async (orig) => ({
  ...(await orig<typeof import('@/api/fleet')>()),
  fleetApi: { listDocuments: vi.fn(() => Promise.resolve({ data: { data: [] } })), uploadDocument: vi.fn(), deleteDocument: vi.fn() },
}))
vi.mock('@/components/fleet/DocumentsPanel', () => ({
  // Stand-in that reports an upload, so the section's refresh can be checked.
  default: ({ onChange }: { onChange?: () => void }) => <button type="button" onClick={() => onChange?.()}>Fake upload</button>,
}))

const agreement = { id: 4, status: 'active', contract_version: null } as unknown as RentAgreementDetail
const version = (over: Partial<ContractVersion> = {}): ContractVersion => ({
  id: 11, version: 1, status: 'issued', signed: false, approved_at: null, approved_by: null,
  issued_at: '2026-12-17T08:00:00+03:00', issued_by: 'Eli', documents: [], ...over,
})
const ok = <T,>(data: T) => ({ data: { data } }) as never

describe('ContractSection', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks(); signInVehicle() })

  it('labels the contract state', () => {
    expect(contractStatus(null).label).toBe('Contract not issued')
    expect(contractStatus(version()).label).toBe('Contract v1: awaiting signed copy')
    expect(contractStatus(version({ signed: true })).label).toBe('Contract v1: awaiting approval')
    expect(contractStatus(version({ status: 'approved', signed: true })).label).toBe('Contract v1 approved')
  })

  it('issues the first version after a confirmation', async () => {
    vi.mocked(rentApi.listContracts).mockResolvedValue(ok([]))
    vi.mocked(rentApi.issueContract).mockResolvedValue(ok(version()))
    renderFleet(<ContractSection agreement={agreement} />)

    await userEvent.click(await screen.findByRole('button', { name: 'Issue contract' }))
    expect(screen.getByText(/freezes today's details, rent and contract terms as version 1/)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Issue version 1' }))
    await waitFor(() => expect(rentApi.issueContract).toHaveBeenCalledWith(4))
  })

  it('approves the latest version only once its signed copy is there, and lists earlier versions', async () => {
    vi.mocked(rentApi.listContracts).mockResolvedValue(ok([version({ id: 12, version: 2, signed: true }), version({ status: 'superseded' })]))
    vi.mocked(rentApi.approveContract).mockResolvedValue(ok(version({ id: 12, version: 2, status: 'approved', signed: true })))
    renderFleet(<ContractSection agreement={agreement} />)

    expect(await screen.findByText('Version 2')).toBeInTheDocument()
    expect(screen.getByText(/Version 1 · issued 2026-12-17/)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Approve' }))
    await waitFor(() => expect(rentApi.approveContract).toHaveBeenCalledWith(12))
  })

  it('keeps Approve disabled without a signed copy, and hidden without the permission', async () => {
    vi.mocked(rentApi.listContracts).mockResolvedValue(ok([version()]))
    const { unmount } = renderFleet(<ContractSection agreement={agreement} />)
    expect(await screen.findByRole('button', { name: 'Approve' })).toBeDisabled()
    unmount()

    localStorage.clear()
    signInVehicle(['fleet.view', 'rent.view', 'rent.manage'])
    renderFleet(<ContractSection agreement={agreement} />)
    expect(await screen.findByText('Version 1')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Approve' })).toBeNull()
  })

  it('reloads the versions after a signed copy is uploaded, so Approve updates', async () => {
    vi.mocked(rentApi.listContracts)
      .mockResolvedValueOnce(ok([version()]))
      .mockResolvedValue(ok([version({ signed: true })]))
    renderFleet(<ContractSection agreement={agreement} />)
    expect(await screen.findByRole('button', { name: 'Approve' })).toBeDisabled()

    await userEvent.click(screen.getByRole('button', { name: 'Fake upload' }))
    await waitFor(() => expect(screen.getByRole('button', { name: 'Approve' })).toBeEnabled())
  })
})
