import { it, expect, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import PnlPage from './PnlPage'
import { makeEntitlements, signIn } from '@/test/entitlements'

function renderPage() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  render(
    <QueryClientProvider client={qc}><AuthProvider><MemoryRouter>
      <PnlPage />
    </MemoryRouter></AuthProvider></QueryClientProvider>
  )
}

beforeEach(() => {
  localStorage.clear()
  signIn('admin', makeEntitlements())
})

it('P&L page renders date inputs and download button', () => {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false, enabled: false } } })
  render(
    <QueryClientProvider client={qc}><AuthProvider><MemoryRouter>
      <PnlPage />
    </MemoryRouter></AuthProvider></QueryClientProvider>
  )
  expect(screen.getByRole('heading', { name: /p.l report/i })).toBeInTheDocument()
  expect(screen.getByRole('button', { name: /download monthly pdf/i })).toBeInTheDocument()
  expect(screen.getByRole('button', { name: /generate report/i })).toBeInTheDocument()
})

it('hides the PDF download from a role without reports.download', () => {
  signIn('store_keeper', makeEntitlements(), { permissions: ['reports.pnl', 'stock.view'] })
  renderPage()
  expect(screen.getByRole('button', { name: /generate report/i })).toBeInTheDocument()
  expect(screen.queryByRole('button', { name: /download monthly pdf/i })).toBeNull()
})
