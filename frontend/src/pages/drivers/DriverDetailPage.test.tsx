import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { fleetApi, type DriverDetail } from '@/api/fleet'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet, axiosError } from '@/test/fleetTestUtils'
import DriverDetailPage from './DriverDetailPage'

// Rent has its own tests (RentCard.test.tsx); keep these V1 tests off the network.
vi.mock('@/components/fleet/RentCard', () => ({ default: () => null }))
vi.mock('@/api/fleet', () => ({
  fleetApi: { getDriver: vi.fn(), updateDriver: vi.fn(), createGuarantor: vi.fn(), updateGuarantor: vi.fn(), deleteGuarantor: vi.fn(), deleteDriver: vi.fn() },
}))
vi.mock('@/components/fleet/DocumentsPanel', () => ({
  default: ({ ownerType, ownerId, canEdit }: { ownerType: string; ownerId: number; canEdit: boolean }) => (
    <div data-testid={`docs-${ownerType}-${ownerId}`}>{canEdit ? 'docs-edit' : 'docs-view'}</div>
  ),
}))

const driver = (over: Partial<DriverDetail> = {}): DriverDetail => ({
  id: 7, full_name: 'Juma Ali', phone: '255712345678', status: 'active', current_vehicle: { id: 3, plate_number: 'MC123ABC' },
  national_id: null, licence_number: null, licence_class: null, licence_expiry: null, date_of_birth: null, address: null,
  emergency_contact_name: null, emergency_contact_phone: null, notes: null, created_at: null, guarantors: [],
  assignments: [{ id: 1, vehicle: { id: 3, plate_number: 'MC123ABC' }, starts_on: '2026-01-01', ends_on: null, end_reason: null }],
  ...over,
})
const guarantor = { id: 9, driver_id: 7, full_name: 'Asha Said', phone: '255700000001', national_id: null, relationship: 'Sister', address: null, occupation: null, notes: null }

const show = (d: DriverDetail) => vi.mocked(fleetApi.getDriver).mockResolvedValue({ data: { data: d } } as never)
const open = () => renderFleet(<DriverDetailPage />, '/drivers/7', '/drivers/:id')

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  signInVehicle()
})

describe('DriverDetailPage', () => {
  it('lists a guarantor after adding one, with documents for driver and guarantor', async () => {
    vi.mocked(fleetApi.getDriver)
      .mockResolvedValueOnce({ data: { data: driver() } } as never)
      .mockResolvedValue({ data: { data: driver({ guarantors: [guarantor] }) } } as never)
    vi.mocked(fleetApi.createGuarantor).mockResolvedValue({ data: { data: guarantor } } as never)
    open()
    await screen.findByRole('heading', { name: 'Juma Ali' })
    await userEvent.click(screen.getByRole('button', { name: /add guarantor/i }))
    const dialog = screen.getByRole('dialog')
    await userEvent.type(within(dialog).getByLabelText(/full name/i), 'Asha Said')
    await userEvent.type(within(dialog).getByLabelText(/^phone/i), '0700000001')
    await userEvent.click(within(dialog).getByRole('button', { name: /save guarantor/i }))
    expect(await screen.findByText('Asha Said')).toBeInTheDocument()
    expect(fleetApi.createGuarantor).toHaveBeenCalledWith(7, expect.objectContaining({ full_name: 'Asha Said', phone: '0700000001' }))
    expect(screen.getByTestId('docs-driver-7')).toBeInTheDocument()
    expect(screen.getByTestId('docs-guarantor-9')).toBeInTheDocument()
  })

  it('shows the server error when the status cannot change while assigned', async () => {
    show(driver())
    vi.mocked(fleetApi.updateDriver).mockRejectedValue(axiosError(422, { message: 'x', errors: { status: ["End the driver's assignment first."] } }))
    open()
    await screen.findByRole('heading', { name: 'Juma Ali' })
    await userEvent.selectOptions(screen.getByLabelText(/driver status/i), 'inactive')
    expect(await screen.findByText("End the driver's assignment first.")).toBeInTheDocument()
    expect(fleetApi.updateDriver).toHaveBeenCalledWith(7, expect.objectContaining({ status: 'inactive', full_name: 'Juma Ali' }))
  })

  it('hides every write control from a read-only role', async () => {
    signInVehicle(['fleet.view'])
    show(driver({ guarantors: [guarantor] }))
    open()
    await screen.findByRole('heading', { name: 'Juma Ali' })
    expect(screen.queryByRole('button', { name: /add guarantor/i })).toBeNull()
    expect(screen.queryByRole('link', { name: /^edit$/i })).toBeNull()
    expect(screen.queryByLabelText(/driver status/i)).toBeNull()
    expect(screen.queryByRole('button', { name: /delete/i })).toBeNull()
    expect(screen.getByTestId('docs-driver-7')).toHaveTextContent('docs-view')
  })
})
