import { describe, it, expect, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import UsageBadge from './UsageBadge'
import { signInVehicle, vehicleEntitlements } from '@/test/entitlements'
import { accessFor } from '@/hooks/useEntitlements'

describe('vehicle usage', () => {
  beforeEach(() => localStorage.clear())

  it('renders the vehicles badge and the full message', () => {
    signInVehicle(undefined, vehicleEntitlements({ limits: { vehicles: { max: 5, used: 5 }, users: { max: 3, used: 1 } } }))
    render(<QueryClientProvider client={new QueryClient()}><AuthProvider><UsageBadge limit="vehicles" /></AuthProvider></QueryClientProvider>)
    expect(screen.getByTestId('usage-vehicles')).toHaveTextContent('Vehicles: 5 of 5')
    expect(screen.getByText('Your plan allows 5 vehicles. Contact Biashara Kidigit to add more.')).toBeInTheDocument()
  })

  it('exposes the business type, defaulting to retail', () => {
    expect(accessFor(null).businessType).toBe('retail')
    expect(accessFor(null, 'vehicle').businessType).toBe('vehicle')
  })
})
