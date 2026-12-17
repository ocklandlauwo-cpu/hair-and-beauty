import { describe, it, expect, vi, beforeEach } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { platformApi } from '@/api/platform'
import AddAddonDialog from './AddAddonDialog'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))
vi.mock('@/api/platform', async (orig) => ({ ...(await orig<typeof import('@/api/platform')>()), platformApi: { createEntry: vi.fn() } }))

function renderDialog() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={qc}><AddAddonDialog businessId={7} smsPack={{ size: 100, price: 10000 }} onClose={() => {}} /></QueryClientProvider>)
}

describe('AddAddonDialog', () => {
  beforeEach(() => vi.clearAllMocks())

  it('sells SMS in packs at the fixed price', async () => {
    vi.mocked(platformApi.createEntry).mockResolvedValue({ data: { data: {} } } as never)
    renderDialog()
    const u = userEvent.setup()
    await u.selectOptions(screen.getByLabelText('Type'), 'sms')
    const packs = screen.getByLabelText('Packs of 100 SMS')
    await u.clear(packs)
    await u.type(packs, '3')
    expect(screen.getByLabelText('Amount (TZS)')).toHaveValue('30,000')
    expect(screen.getByText(/300 SMS at TZS 10,000 per 100/)).toBeInTheDocument()
    await u.selectOptions(screen.getByLabelText('Payment method'), 'cash')
    await u.click(screen.getByRole('button', { name: 'Save' }))
    await waitFor(() => expect(platformApi.createEntry).toHaveBeenCalledWith(7, expect.objectContaining({ addon_type: 'sms', addon_quantity: 300, amount: 30000 })))
  })

  it('keeps a free amount for other add-ons', async () => {
    vi.mocked(platformApi.createEntry).mockResolvedValue({ data: { data: {} } } as never)
    renderDialog()
    const u = userEvent.setup()
    expect(screen.getByLabelText('Quantity')).toBeInTheDocument()
    await u.type(screen.getByLabelText('Amount (TZS)'), '15000')
    await u.selectOptions(screen.getByLabelText('Payment method'), 'cash')
    await u.click(screen.getByRole('button', { name: 'Save' }))
    await waitFor(() => expect(platformApi.createEntry).toHaveBeenCalledWith(7, expect.objectContaining({ addon_type: 'branch', addon_quantity: 1, amount: 15000 })))
  })
})
