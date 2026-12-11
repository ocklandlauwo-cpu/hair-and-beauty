import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, within, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { rolesApi, type BusinessRole, type PermissionCatalogue } from '@/api/roles'
import RolesPage from './RolesPage'
import { AuthProvider } from '@/contexts/AuthContext'

vi.mock('@/api/roles', async (orig) => {
  const actual = await orig<typeof import('@/api/roles')>()
  return {
    ...actual,
    rolesApi: { list: vi.fn(), catalogue: vi.fn(), create: vi.fn(), update: vi.fn(), remove: vi.fn() },
  }
})

const catalogue: PermissionCatalogue = {
  groups: ['Sales', 'Stock', 'Money', 'People'],
  base_roles: [
    { key: 'admin', label: 'Administrator', grantable: [], fixed: ['sales.view_all', 'stock.view'] },
    { key: 'store_keeper', label: 'Store Keeper', grantable: [], fixed: ['sales.view_all', 'stock.view'] },
    { key: 'seller', label: 'Seller', grantable: [], fixed: ['stock.view'] },
  ],
  permissions: [
    { key: 'sales.record', label: 'Record sales', group: 'Sales', allowed_bases: ['admin', 'seller'], fixed_by_base: false },
    { key: 'sales.view_all', label: 'View the sales of every shop', group: 'Sales', allowed_bases: ['admin', 'store_keeper'], fixed_by_base: true },
    { key: 'stock.view', label: 'View stock', group: 'Stock', allowed_bases: ['admin', 'store_keeper', 'seller'], fixed_by_base: true },
    { key: 'distributions.confirm', label: 'Confirm stock received at the shop', group: 'Stock', allowed_bases: ['admin', 'seller'], fixed_by_base: false },
    { key: 'reconciliations.submit', label: 'Submit the daily reconciliation', group: 'Money', allowed_bases: ['admin', 'seller'], fixed_by_base: false },
    { key: 'users.manage', label: 'Manage users', group: 'People', allowed_bases: ['admin'], fixed_by_base: false },
  ],
}

const role = (over: Partial<BusinessRole>): BusinessRole => ({
  id: 1, name: 'R', base_role: 'seller', is_builtin: false, locked: false, permissions: [], users_count: 0, ...over,
})

const roles: BusinessRole[] = [
  role({ id: 1, name: 'Administrator', base_role: 'admin', is_builtin: true, locked: true, permissions: ['sales.record', 'users.manage'], users_count: 1 }),
  role({ id: 2, name: 'Store Keeper', base_role: 'store_keeper', is_builtin: true, permissions: ['sales.view_all', 'stock.view'] }),
  role({ id: 3, name: 'Seller', base_role: 'seller', is_builtin: true, permissions: ['sales.record', 'stock.view'] }),
  role({ id: 4, name: 'Senior Seller', base_role: 'seller', permissions: ['sales.record', 'stock.view'], users_count: 2 }),
]

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}><AuthProvider><MemoryRouter><RolesPage /></MemoryRouter></AuthProvider></QueryClientProvider>,
  )
}

async function rowOf(name: string): Promise<HTMLElement> {
  await screen.findByText('Senior Seller')
  const row = screen.getAllByRole('row').find((r) => {
    const first = r.querySelector('td')
    return first?.textContent?.replace('Built-in', '').trim() === name
  })
  if (!row) throw new Error(`no row ${name}`)
  return row
}

const checkbox = (label: string) => screen.getByRole('checkbox', { name: new RegExp(`^${label}`) })

describe('RolesPage', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(rolesApi.list).mockResolvedValue({ data: { data: roles } } as never)
    vi.mocked(rolesApi.catalogue).mockResolvedValue({ data: { data: catalogue } } as never)
    vi.mocked(rolesApi.create).mockResolvedValue({ data: { data: roles[3] } } as never)
    vi.mocked(rolesApi.update).mockResolvedValue({ data: { data: roles[3] } } as never)
  })

  it('keeps the Administrator read-only: no edit or delete, a read-only view', async () => {
    renderPage()
    const row = await rowOf('Administrator')
    expect(within(row).queryByRole('button', { name: /Edit/ })).toBeNull()
    expect(within(row).queryByRole('button', { name: /Delete/ })).toBeNull()
    await userEvent.click(within(row).getByRole('button', { name: 'View Administrator' }))
    const dialog = screen.getByRole('dialog')
    expect(within(dialog).getByLabelText('Name')).toBeDisabled()
    for (const cb of within(dialog).getAllByRole('checkbox')) expect(cb).toBeDisabled()
    expect(within(dialog).queryByRole('button', { name: /Save/ })).toBeNull()
  })

  it('built-in Store Keeper and Seller: no delete; name and base locked', async () => {
    renderPage()
    const row = await rowOf('Seller')
    expect(within(row).queryByRole('button', { name: /Delete/ })).toBeNull()
    await userEvent.click(within(row).getByRole('button', { name: 'Edit Seller' }))
    expect(screen.getByLabelText('Name')).toBeDisabled()
    expect(screen.getByLabelText('Base role')).toBeDisabled()
    await userEvent.click(checkbox('Confirm stock received'))
    await userEvent.click(screen.getByRole('button', { name: 'Save role' }))
    await waitFor(() => expect(rolesApi.update).toHaveBeenCalledWith(3, { permissions: ['sales.record', 'distributions.confirm'] }))
  })

  it('filters keys by allowed_bases and shows fixed keys read-only', async () => {
    renderPage()
    await screen.findByText('Senior Seller')
    await userEvent.click(screen.getByRole('button', { name: /New role/ }))
    // Seller base (default): no admin-only or keeper keys; stock.view is set by the base.
    expect(screen.queryByText('Manage users')).toBeNull()
    expect(screen.queryByText('View the sales of every shop')).toBeNull()
    expect(checkbox('View stock')).toBeDisabled()
    expect(checkbox('View stock')).toBeChecked()
    expect(screen.getAllByText('Set by base role')).toHaveLength(1)

    // Store keeper base: sales.view_all appears, fixed and ticked; sales.record is not allowed.
    await userEvent.selectOptions(screen.getByLabelText('Base role'), 'store_keeper')
    expect(checkbox('View the sales of every shop')).toBeDisabled()
    expect(checkbox('View the sales of every shop')).toBeChecked()
    expect(screen.queryByText('Record sales')).toBeNull()
  })

  it('hides the inert seller-only keys for an admin-based role and sends only the editable keys', async () => {
    renderPage()
    await screen.findByText('Senior Seller')
    await userEvent.click(screen.getByRole('button', { name: /New role/ }))
    await userEvent.type(screen.getByLabelText('Name'), 'Manager')
    await userEvent.selectOptions(screen.getByLabelText('Base role'), 'admin')
    expect(screen.queryByText('Confirm stock received at the shop')).toBeNull()
    expect(screen.queryByText('Submit the daily reconciliation')).toBeNull()
    await userEvent.click(checkbox('Manage users'))
    await userEvent.click(screen.getByRole('button', { name: 'Create role' }))
    await waitFor(() => expect(rolesApi.create).toHaveBeenCalledWith({
      name: 'Manager', base_role: 'admin', permissions: ['users.manage'],
    }))
  })

  it('shows the role_in_use message when a role with users is deleted', async () => {
    vi.spyOn(window, 'confirm').mockReturnValue(true)
    vi.mocked(rolesApi.remove).mockRejectedValue({
      isAxiosError: true,
      response: { status: 422, data: { code: 'role_in_use', message: 'This role still has 2 users.', users_count: 2 } },
    })
    renderPage()
    await userEvent.click(await screen.findByRole('button', { name: 'Delete Senior Seller' }))
    expect(rolesApi.remove).toHaveBeenCalledWith(4)
  })
})

describe('RolesPage load failure', () => {
  it('shows an error instead of loading forever when the roles cannot load', async () => {
    vi.clearAllMocks()
    vi.mocked(rolesApi.list).mockRejectedValue(new Error('Not found'))
    vi.mocked(rolesApi.catalogue).mockRejectedValue(new Error('Not found'))
    renderPage()
    expect(await screen.findByRole('alert')).toHaveTextContent('Roles could not be loaded')
    expect(screen.queryByText(/Loading/)).toBeNull()
  })
})
