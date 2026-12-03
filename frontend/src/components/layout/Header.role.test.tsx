import { describe, it, expect, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { AuthProvider } from '@/contexts/AuthContext'
import Header from './Header'

function renderAs(user: Record<string, unknown>) {
  localStorage.setItem('auth_token', 't')
  localStorage.setItem('auth_user', JSON.stringify({
    id: 1, name: 'Asha', email: 'a@t.test', location_id: 2, is_active: true, business: { id: 1, name: 'Biz' }, ...user,
  }))
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter><Header onMenuClick={() => {}} /></MemoryRouter></AuthProvider></QueryClientProvider>)
}

describe('Header role badge', () => {
  beforeEach(() => localStorage.clear())

  it("shows the user's custom role name", () => {
    renderAs({ role: 'seller', role_id: 9, custom_role: { id: 9, name: 'Senior Seller', base_role: 'seller' } })
    expect(screen.getByText('Senior Seller')).toBeInTheDocument()
    expect(screen.queryByText('seller')).toBeNull()
  })

  it('falls back to the base role without a custom role', () => {
    renderAs({ role: 'store_keeper' })
    expect(screen.getByText('store keeper')).toBeInTheDocument()
  })
})
