import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import UsersPage from './UsersPage'
import { usersApi } from '@/api/users'
import { makeEntitlements, signIn } from '@/test/entitlements'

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
      { id: 9, name: 'Senior Seller', base_role: 'seller', is_builtin: false, locked: false, permissions: [], users_count: 0 },
    ] } })),
  },
}))
vi.mock('@/api/locations', () => ({
  locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [
    { id: 4, name: 'Shop A', type: 'shop', is_active: true },
  ] } })) },
}))

function renderPage() {
  signIn('admin', makeEntitlements())
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter><UsersPage /></MemoryRouter></AuthProvider></QueryClientProvider>)
}

describe('Users page role select', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('lists the business roles and sends role_id on create', async () => {
    vi.mocked(usersApi.create).mockResolvedValue({ data: { data: {} } } as never)
    renderPage()
    // The table shows the role name.
    expect(await screen.findByText('Administrator')).toBeInTheDocument()
    const user = userEvent.setup()
    await user.click(screen.getByRole('button', { name: /add user/i }))
    const select = screen.getByLabelText('Role')
    await waitFor(() => expect(within(select).getByRole('option', { name: 'Senior Seller' })).toBeInTheDocument())
    await user.type(screen.getByLabelText('Name'), 'Neema')
    await user.type(screen.getByLabelText('Email'), 'n@x.com')
    await user.type(screen.getByLabelText(/^Password/), 'password1')
    await user.selectOptions(select, 'Senior Seller')
    await user.selectOptions(screen.getByLabelText(/Location/), '4')
    await user.click(screen.getAllByRole('button', { name: 'Add User' }).at(-1)!)
    await waitFor(() => expect(usersApi.create).toHaveBeenCalledWith(expect.objectContaining({ role_id: 9, location_id: 4 })))
    expect(vi.mocked(usersApi.create).mock.calls[0][0]).not.toHaveProperty('role')
  })

  it('shows the last_admin message from the server', async () => {
    vi.mocked(usersApi.update).mockRejectedValue({
      isAxiosError: true,
      response: { status: 422, data: { code: 'last_admin', message: 'The business needs at least one active Administrator.' } },
    })
    renderPage()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Edit Ann Admin' }))
    const select = screen.getByLabelText('Role')
    await waitFor(() => expect(select).toHaveValue('1'))
    await user.selectOptions(select, 'Store Keeper')
    await user.click(screen.getByRole('button', { name: 'Save Changes' }))
    await waitFor(() => expect(usersApi.update).toHaveBeenCalledWith(5, expect.objectContaining({ role_id: 2 })))
    expect(await screen.findByText('The business needs at least one active Administrator.')).toBeInTheDocument()
  })

  it('does not send role_id when an edit leaves the role alone', async () => {
    vi.mocked(usersApi.update).mockResolvedValue({ data: { data: {} } } as never)
    renderPage()
    const user = userEvent.setup()
    await user.click(await screen.findByRole('button', { name: 'Edit Ann Admin' }))
    await waitFor(() => expect(screen.getByLabelText('Role')).toHaveValue('1'))
    await user.clear(screen.getByLabelText('Name'))
    await user.type(screen.getByLabelText('Name'), 'Ann B')
    await user.click(screen.getByRole('button', { name: 'Save Changes' }))
    await waitFor(() => expect(usersApi.update).toHaveBeenCalled())
    expect(vi.mocked(usersApi.update).mock.calls[0][1]).not.toHaveProperty('role_id')
    expect(vi.mocked(usersApi.update).mock.calls[0][1]).toMatchObject({ name: 'Ann B' })
  })
})
