import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import RoleFormModal from '@/pages/roles/RoleFormModal'
import type { PermissionCatalogue } from '@/api/roles'
import { signInVehicle } from '@/test/entitlements'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))

const catalogue: PermissionCatalogue = {
  groups: ['Fleet', 'People'],
  base_roles: [{ key: 'admin', label: 'Administrator', grantable: [], fixed: [] }],
  permissions: [
    { key: 'fleet.view', label: 'View vehicles, drivers and assignments', group: 'Fleet', allowed_bases: ['admin'], fixed_by_base: false },
    { key: 'users.manage', label: 'Manage users', group: 'People', allowed_bases: ['admin'], fixed_by_base: false },
  ],
}

describe('Role form for a vehicle business', () => {
  beforeEach(() => localStorage.clear())

  it('fixes the base role to Administrator and lists the catalogue keys', () => {
    signInVehicle()
    const qc = new QueryClient()
    render(<QueryClientProvider client={qc}><AuthProvider><RoleFormModal catalogue={catalogue} role={null} onClose={() => {}} /></AuthProvider></QueryClientProvider>)
    const base = screen.getByLabelText('Base role') as HTMLSelectElement
    expect(base.value).toBe('admin')
    expect(base).toBeDisabled()
    expect(Array.from(base.options).map((o) => o.text)).toEqual(['Administrator'])
    expect(screen.getByLabelText('View vehicles, drivers and assignments')).toBeInTheDocument()
    expect(screen.queryByText(/shop data/i)).toBeNull()
  })
})
