import { describe, it, expect, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import Sidebar from './Sidebar'
import { signInVehicle } from '@/test/entitlements'

function renderSidebar() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}><AuthProvider><MemoryRouter><Sidebar isOpen onClose={() => {}} /></MemoryRouter></AuthProvider></QueryClientProvider>,
  )
}

const names = () => screen.getAllByRole('link').map((l) => l.textContent)

describe('Sidebar for a vehicle business', () => {
  beforeEach(() => localStorage.clear())

  it('shows exactly the fleet, rent, operations and shared screens', () => {
    signInVehicle()
    renderSidebar()
    expect(names()).toEqual(['Dashboard', 'Fleet', 'Drivers', 'Assignments', 'Rent', 'Expenses', 'Incidents', 'Reminders', 'Reports', 'Users', 'Roles', 'Settings', 'Subscription'])
    expect(screen.queryByRole('button', { name: 'Product Cycle' })).toBeNull()
  })

  it('hides Users, Roles, Settings and Subscription without their permissions', () => {
    signInVehicle(['fleet.view'])
    renderSidebar()
    expect(names()).toEqual(['Dashboard', 'Fleet', 'Drivers', 'Assignments', 'Expenses', 'Incidents', 'Reminders', 'Reports'])
  })

  it('shows Rent only with rent.view', () => {
    signInVehicle(['fleet.view', 'rent.view'])
    renderSidebar()
    expect(names()).toEqual(['Dashboard', 'Fleet', 'Drivers', 'Assignments', 'Rent', 'Expenses', 'Incidents', 'Reminders', 'Reports'])
  })

  it('hides the Fleet screens without fleet.view', () => {
    signInVehicle(['users.manage', 'settings.manage'])
    renderSidebar()
    expect(names()).toEqual(['Users', 'Settings', 'Subscription'])
  })
})
