import { describe, it, expect, beforeEach } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { createMemoryRouter, RouterProvider } from 'react-router-dom'
import { AuthProvider } from '@/contexts/AuthContext'
import EntitlementRoute from './EntitlementRoute'
import { makeEntitlements, signIn, starterEntitlements } from '@/test/entitlements'
import type { BusinessEntitlements } from '@/types'

function renderAt(path: string, ent: BusinessEntitlements) {
  signIn('admin', ent)
  const router = createMemoryRouter([
    { element: <EntitlementRoute feature="branch_comparison" />, children: [{ path: '/graphs', element: <div>graphs screen</div> }] },
    { element: <EntitlementRoute modules={['customers']} />, children: [{ path: '/clients', element: <div>clients screen</div> }] },
  ], { initialEntries: [path] })
  const qc = new QueryClient()
  return render(<QueryClientProvider client={qc}><AuthProvider><RouterProvider router={router} /></AuthProvider></QueryClientProvider>)
}

describe('EntitlementRoute', () => {
  beforeEach(() => localStorage.clear())

  it('renders the screen when the plan includes the feature', () => {
    renderAt('/graphs', makeEntitlements())
    expect(screen.getByText('graphs screen')).toBeInTheDocument()
  })

  it('renders the upgrade page for a locked feature', () => {
    renderAt('/graphs', starterEntitlements())
    expect(screen.queryByText('graphs screen')).toBeNull()
    expect(screen.getByTestId('upgrade-message')).toHaveTextContent('Available on Professional plan — contact Biashara Kidigit')
  })

  it('renders the not-enabled page for a module that is off', () => {
    renderAt('/clients', starterEntitlements())
    expect(screen.queryByText('clients screen')).toBeNull()
    expect(screen.getByTestId('upgrade-message')).toHaveTextContent('This module is not enabled for your business.')
  })
})
