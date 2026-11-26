import { describe, it, expect, vi } from 'vitest'
import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { platformApi } from '@/api/platform'
import BusinessesPage from './BusinessesPage'

vi.mock('@/api/platform', () => ({
  platformApi: { businesses: vi.fn() },
}))

describe('BusinessesPage', () => {
  it('lists businesses', async () => {
    vi.mocked(platformApi.businesses).mockResolvedValue({
      data: {
        data: [
          { id: 1, name: 'Hair & Beauty Intelligence', slug: 'hair-beauty', industry: 'beauty', is_active: true, users_count: 4 },
        ],
      },
    } as never)
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<QueryClientProvider client={qc}><BusinessesPage /></QueryClientProvider>)
    expect(await screen.findByText('Hair & Beauty Intelligence')).toBeInTheDocument()
    expect(screen.getByText('beauty')).toBeInTheDocument()
    expect(screen.getByText('Active')).toBeInTheDocument()
  })

  it('shows an error instead of an empty list when loading fails', async () => {
    vi.mocked(platformApi.businesses).mockRejectedValue(new Error('Network Error'))
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    render(<QueryClientProvider client={qc}><BusinessesPage /></QueryClientProvider>)
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not load businesses.')
    expect(screen.queryByText('No businesses found.')).not.toBeInTheDocument()
  })
})
