import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fleetApi } from '@/api/fleet'
import { axiosError } from '@/test/fleetTestUtils'
import VehicleStatusDialog from './VehicleStatusDialog'

vi.mock('@/api/fleet', () => ({ fleetApi: { changeVehicleStatus: vi.fn() } }))

beforeEach(() => vi.clearAllMocks())

function open() {
  return render(
    <QueryClientProvider client={new QueryClient()}>
      <VehicleStatusDialog vehicleId={5} current="available" onClose={() => {}} />
    </QueryClientProvider>,
  )
}

describe('VehicleStatusDialog', () => {
  it('does not offer assigned and shows the server error', async () => {
    vi.mocked(fleetApi.changeVehicleStatus).mockRejectedValue(axiosError(422, { message: "End the driver's assignment first." }))
    open()
    const select = screen.getByLabelText(/new status/i)
    expect(Array.from((select as HTMLSelectElement).options).map(o => o.value)).not.toContain('assigned')
    await userEvent.selectOptions(select, 'maintenance')
    await userEvent.type(screen.getByLabelText(/reason/i), 'Engine')
    await userEvent.click(screen.getByRole('button', { name: /^change status$/i }))
    expect(await screen.findByText("End the driver's assignment first.")).toBeInTheDocument()
    expect(fleetApi.changeVehicleStatus).toHaveBeenCalledWith(5, { status: 'maintenance', reason: 'Engine' })
  })

  it('refreshes assignments and drivers on success (stolen/disposed end the open assignment)', async () => {
    vi.mocked(fleetApi.changeVehicleStatus).mockResolvedValue({ data: {} } as never)
    const qc = new QueryClient()
    const spy = vi.spyOn(qc, 'invalidateQueries')
    render(<QueryClientProvider client={qc}><VehicleStatusDialog vehicleId={5} current="available" onClose={() => {}} /></QueryClientProvider>)
    await userEvent.click(screen.getByRole('button', { name: /^change status$/i }))
    await vi.waitFor(() => expect(spy).toHaveBeenCalledWith({ queryKey: ['assignments'] }))
    expect(spy).toHaveBeenCalledWith({ queryKey: ['drivers'] })
  })
})
