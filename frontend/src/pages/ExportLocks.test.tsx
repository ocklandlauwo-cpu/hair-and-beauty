import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { ReactNode } from 'react'
import { AuthProvider } from '@/contexts/AuthContext'
import PnlPage from './PnlPage'
import ClientsPage from './ClientsPage'
import { makeEntitlements, signIn, starterEntitlements } from '@/test/entitlements'

vi.mock('@/api/clients', () => ({
  clientsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [], meta: { current_page: 1, last_page: 1, per_page: 50, total: 0 } } })) },
}))
vi.mock('@/api/categories', () => ({ categoriesApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))
vi.mock('@/api/locations', () => ({ locationsApi: { list: vi.fn(() => Promise.resolve({ data: { data: [] } })) } }))

function wrap(ui: ReactNode) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  return render(<QueryClientProvider client={qc}><AuthProvider><MemoryRouter>{ui}</MemoryRouter></AuthProvider></QueryClientProvider>)
}

const LOCK = 'Available on Business plan — contact Biashara Kidigit'

describe('excel_pdf_reports locks', () => {
  beforeEach(() => localStorage.clear())

  it('locks the monthly PDF download without excel_pdf_reports', () => {
    signIn('admin', starterEntitlements({ modules: ['customers'] }))
    wrap(<PnlPage />)
    const btn = screen.getByRole('button', { name: /download monthly pdf/i })
    expect(btn).toBeDisabled()
    expect(btn).toHaveAttribute('title', LOCK)
  })

  it('keeps the monthly PDF download with excel_pdf_reports', () => {
    signIn('admin', makeEntitlements())
    wrap(<PnlPage />)
    expect(screen.getByRole('button', { name: /download monthly pdf/i })).not.toHaveAttribute('title')
  })

  it('locks the clients Download CSV without excel_pdf_reports', async () => {
    signIn('admin', starterEntitlements({ modules: ['customers'] }))
    wrap(<ClientsPage />)
    await userEvent.setup().click(screen.getByRole('button', { name: /whatsapp campaign/i }))
    const btn = screen.getByRole('button', { name: /download csv/i })
    expect(btn).toBeDisabled()
    expect(btn).toHaveAttribute('title', LOCK)
  })
})
