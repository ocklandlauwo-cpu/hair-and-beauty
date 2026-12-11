import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import UsersPage from './UsersPage'
import { usersApi } from '@/api/users'
import { locationsApi } from '@/api/locations'
import { signInVehicle } from '@/test/entitlements'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))
vi.mock('@/api/users', () => ({
  usersApi: {
    list: vi.fn(() => Promise.resolve({ data: {
      data: [{ id: 5, name: 'Ann Admin', email: 'a@x.com', role: 'admin', role_id: 1, location_id: null, is_active: true, created_at: '', updated_at: '' }],
      meta: { current_page: 1, last_page: 1, per_page: 50, total: 1 },
    } })),
    create: vi.fn(),
    update: vi.fn(),
  },
}))
vi.mock('@/api/roles', () => ({
  rolesApi: {
    list: vi.fn(() => Promise.resolve({ data: { data: [
      { id: 1, name: 'Administrator', base_role: 'admin', is_builtin: true, locked: true, permissions: [], users_count: 1 },
      { id: 2, name: 'Store Keeper', base_role: 'store_keeper', is_builtin: true, locked: false, permissions: [], users_count: 0 },
      { id: 3, name: 'Seller', base_role: 'seller', is_builtin: true, locked: false, permissions: [], users_count: 0 },
      { id: 9, name: 'Collection Officer', base_role: 'admin', is_builtin: false, locked: false, permissions: ['fleet.view'], users_count: 0 },
    ] } })),
  },
}))
vi.mock('@/api/locations', () => ({ locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))

describe('Users page for a vehicle business', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('has no shop field, offers only admin-base roles and never loads locations', async () => {
    signInVehicle()
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter><UsersPage /></MemoryRouter></AuthProvider></QueryClientProvider>)
    expect(await screen.findByText('Ann Admin')).toBeInTheDocument()
    expect(screen.queryByText('Location')).toBeNull()

    const user = userEvent.setup()
    await user.click(screen.getByRole('button', { name: /add user/i }))
    const select = screen.getByLabelText('Role')
    await waitFor(() => expect(within(select).getByRole('option', { name: 'Collection Officer' })).toBeInTheDocument())
    expect(within(select).getByRole('option', { name: 'Administrator' })).toBeInTheDocument()
    expect(within(select).queryByRole('option', { name: 'Seller' })).toBeNull()
    expect(within(select).queryByRole('option', { name: 'Store Keeper' })).toBeNull()
    expect(screen.queryByLabelText(/Location/)).toBeNull()
    expect(locationsApi.list).not.toHaveBeenCalled()
  })

  it('creates a user with role_id and no location', async () => {
    vi.mocked(usersApi.create).mockResolvedValue({ data: { data: {} } } as never)
    signInVehicle()
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter><UsersPage /></MemoryRouter></AuthProvider></QueryClientProvider>)
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: /add user/i }))
    const select = screen.getByLabelText('Role')
    await waitFor(() => expect(within(select).getByRole('option', { name: 'Collection Officer' })).toBeInTheDocument())
    await user.type(screen.getByLabelText('Name'), 'Neema')
    await user.type(screen.getByLabelText('Email'), 'n@x.com')
    await user.type(screen.getByLabelText(/^Password/), 'password1')
    await user.selectOptions(select, 'Collection Officer')
    await user.click(screen.getAllByRole('button', { name: 'Add User' }).at(-1)!)
    await waitFor(() => expect(usersApi.create).toHaveBeenCalledTimes(1))
    const sent = vi.mocked(usersApi.create).mock.calls[0][0]
    expect(sent.role_id).toBe(9)
    expect(sent.location_id).toBeUndefined()
  })
})
