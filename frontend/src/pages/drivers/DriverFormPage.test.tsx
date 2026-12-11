import { describe, it, expect, vi, beforeEach } from 'vitest'
import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { fleetApi } from '@/api/fleet'
import { signInVehicle } from '@/test/entitlements'
import { renderFleet, axiosError } from '@/test/fleetTestUtils'
import DriverFormPage from './DriverFormPage'

vi.mock('@/api/fleet', () => ({
  fleetApi: { createDriver: vi.fn(), updateDriver: vi.fn(), getDriver: vi.fn() },
}))

beforeEach(() => {
  localStorage.clear()
  vi.clearAllMocks()
  signInVehicle()
})

describe('DriverFormPage', () => {
  it('links to the existing driver when the phone is a duplicate', async () => {
    vi.mocked(fleetApi.createDriver).mockRejectedValue(axiosError(422, {
      message: 'A driver with this phone number already exists.',
      errors: { phone: ['A driver with this phone number already exists.'] },
      existing_driver_id: 42,
    }))
    renderFleet(<DriverFormPage />, '/drivers/new', '/drivers/new')
    await userEvent.type(screen.getByLabelText(/full name/i), 'Juma Ali')
    await userEvent.type(screen.getByLabelText(/^phone/i), '0712345678')
    await userEvent.click(screen.getByRole('button', { name: /save driver/i }))
    expect(await screen.findByText('A driver with this phone number already exists.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /open existing driver/i })).toHaveAttribute('href', '/drivers/42')
  })

  it('requires name and phone before calling the server', async () => {
    renderFleet(<DriverFormPage />, '/drivers/new', '/drivers/new')
    await userEvent.click(screen.getByRole('button', { name: /save driver/i }))
    expect(fleetApi.createDriver).not.toHaveBeenCalled()
    expect(screen.getByText('Enter the driver’s full name.')).toBeInTheDocument()
  })
})
