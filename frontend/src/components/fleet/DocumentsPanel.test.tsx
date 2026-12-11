import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { fleetApi } from '@/api/fleet'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet } from '@/test/fleetTestUtils'
import DocumentsPanel from './DocumentsPanel'

vi.mock('@/api/fleet', () => ({
  fleetApi: { listDocuments: vi.fn(), uploadDocument: vi.fn(), deleteDocument: vi.fn(), fetchDocumentFile: vi.fn() },
}))

const doc = { id: 1, kind: 'insurance', original_name: 'policy.pdf', mime: 'application/pdf', size_bytes: 2048, created_at: null }

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  signInVehicle()
})

describe('DocumentsPanel', () => {
  it('uploads and lists the result, with kinds limited to the owner type', async () => {
    vi.mocked(fleetApi.listDocuments).mockResolvedValueOnce({ data: { data: [] } } as never).mockResolvedValue({ data: { data: [doc] } } as never)
    vi.mocked(fleetApi.uploadDocument).mockResolvedValue({ data: { data: doc } } as never)
    renderFleet(<DocumentsPanel ownerType="vehicle" ownerId={7} canEdit />)
    const kind = await screen.findByLabelText(/document type/i)
    expect(Array.from((kind as HTMLSelectElement).options).map(o => o.value)).toEqual(['photo', 'registration_card', 'insurance', 'other'])
    await userEvent.selectOptions(kind, 'insurance')
    const file = new File(['x'], 'policy.pdf', { type: 'application/pdf' })
    await userEvent.upload(screen.getByLabelText(/^file$/i), file)
    await userEvent.click(screen.getByRole('button', { name: /upload/i }))
    expect(fleetApi.uploadDocument).toHaveBeenCalledWith({ owner_type: 'vehicle', owner_id: 7, kind: 'insurance', file })
    expect(await screen.findByText('policy.pdf')).toBeInTheDocument()
  })

  it('has no upload or delete controls when read-only', async () => {
    vi.mocked(fleetApi.listDocuments).mockResolvedValue({ data: { data: [doc] } } as never)
    renderFleet(<DocumentsPanel ownerType="vehicle" ownerId={7} canEdit={false} />)
    await screen.findByText('policy.pdf')
    expect(screen.queryByRole('button', { name: /upload/i })).toBeNull()
    expect(screen.queryByRole('button', { name: /delete/i })).toBeNull()
  })

  it('accepts a file with an empty type by its extension, and rejects an unknown extension', async () => {
    vi.mocked(fleetApi.listDocuments).mockResolvedValue({ data: { data: [] } } as never)
    vi.mocked(fleetApi.uploadDocument).mockResolvedValue({ data: { data: doc } } as never)
    renderFleet(<DocumentsPanel ownerType="vehicle" ownerId={7} canEdit />)
    const input = await screen.findByLabelText(/^file$/i)
    const bad = new File(['x'], 'notes.txt', { type: '' })
    await userEvent.upload(input, bad, { applyAccept: false })
    expect(await screen.findByText('Use a JPG, PNG, WebP or PDF file.')).toBeInTheDocument()
    const ok = new File(['x'], 'Scan.JPG', { type: '' })
    await userEvent.upload(input, ok, { applyAccept: false })
    await userEvent.click(screen.getByRole('button', { name: /upload/i }))
    expect(fleetApi.uploadDocument).toHaveBeenCalledWith({ owner_type: 'vehicle', owner_id: 7, kind: 'photo', file: ok })
  })
})
