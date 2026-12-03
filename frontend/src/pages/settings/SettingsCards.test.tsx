import { describe, it, expect, vi, beforeEach } from 'vitest'
import { act, render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AuthProvider } from '@/contexts/AuthContext'
import { toast } from 'sonner'
import { businessApi } from '@/api/business'
import { paymentMethodsApi } from '@/api/paymentMethods'
import BrandingCard from './BrandingCard'
import PaymentMethodsCard from './PaymentMethodsCard'

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }))
vi.mock('@/api/business', async (orig) => ({
  ...(await orig<typeof import('@/api/business')>()),
  businessApi: { updateSettings: vi.fn(), uploadLogo: vi.fn(), removeLogo: vi.fn() },
}))
vi.mock('@/api/paymentMethods', async (orig) => ({
  ...(await orig<typeof import('@/api/paymentMethods')>()),
  paymentMethodsApi: { list: vi.fn(), create: vi.fn(), update: vi.fn() },
}))

function signInWith(business: Record<string, unknown>) {
  localStorage.setItem('auth_token', 't')
  localStorage.setItem('auth_user', JSON.stringify({
    id: 1, name: 'A', email: 'a@x', role: 'admin', location_id: null, is_active: true,
    business: { id: 1, name: 'Legal Ltd', display_name: 'Legal Ltd', logo_url: null, default_wholesale_threshold: 12, ...business },
    created_at: '', updated_at: '',
  }))
}

function renderCard(card: React.ReactNode, qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })) {
  return render(<QueryClientProvider client={qc}><AuthProvider>{card}</AuthProvider></QueryClientProvider>)
}

const brand = (over: Record<string, unknown> = {}) => ({
  data: { data: { name: 'Legal Ltd', display_name: null, logo_url: null, default_wholesale_threshold: 12, ...over } },
})

describe('BrandingCard', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('uploads a logo and shows the preview, then removes it', async () => {
    signInWith({})
    vi.mocked(businessApi.uploadLogo).mockResolvedValue(brand({ logo_url: 'http://x/storage/logos/1-a.png' }) as never)
    vi.mocked(businessApi.removeLogo).mockResolvedValue(brand() as never)
    renderCard(<BrandingCard />)
    const file = new File(['png'], 'logo.png', { type: 'image/png' })
    await userEvent.upload(screen.getByLabelText('Logo file'), file)
    expect(businessApi.uploadLogo).toHaveBeenCalledWith(file)
    expect(await screen.findByRole('img', { name: 'Business logo' })).toHaveAttribute('src', 'http://x/storage/logos/1-a.png')
    await userEvent.click(screen.getByRole('button', { name: /Remove logo/ }))
    await waitFor(() => expect(screen.queryByRole('img', { name: 'Business logo' })).toBeNull())
  })

  it('shows the invalid_logo message and refuses files over 1 MB before sending', async () => {
    signInWith({})
    vi.mocked(businessApi.uploadLogo).mockRejectedValue({
      isAxiosError: true,
      response: { status: 422, data: { code: 'invalid_logo', message: 'The logo must be a PNG, JPG, WebP or SVG image.' } },
    })
    renderCard(<BrandingCard />)
    await userEvent.upload(screen.getByLabelText('Logo file'), new File(['<svg/>'], 'bad.svg', { type: 'image/svg+xml' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('The logo must be a PNG, JPG, WebP or SVG image.')

    vi.mocked(businessApi.uploadLogo).mockClear()
    const big = new File([new Uint8Array(1024 * 1024 + 1)], 'big.png', { type: 'image/png' })
    await userEvent.upload(screen.getByLabelText('Logo file'), big)
    expect(screen.getByRole('alert')).toHaveTextContent('at most 1 MB')
    expect(businessApi.uploadLogo).not.toHaveBeenCalled()
  })

  it('saves the display name and default threshold', async () => {
    signInWith({ display_name: 'Zuri', default_wholesale_threshold: 24 })
    vi.mocked(businessApi.updateSettings).mockResolvedValue({
      data: { data: { settings: {}, entitlements: {}, business: brand({ display_name: 'Zuri Salon' }).data.data } },
    } as never)
    renderCard(<BrandingCard />)
    expect(screen.getByLabelText('Display name')).toHaveValue('Zuri')
    expect(screen.getByLabelText('Default wholesale threshold')).toHaveValue(24)
    await userEvent.clear(screen.getByLabelText('Display name'))
    await userEvent.type(screen.getByLabelText('Display name'), 'Zuri Salon')
    await userEvent.click(screen.getByRole('button', { name: 'Save identity' }))
    await waitFor(() => expect(businessApi.updateSettings).toHaveBeenCalledWith({ display_name: 'Zuri Salon', default_wholesale_threshold: 24 }))
  })
})

describe('BrandingCard fresh data', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks() })

  it('follows /auth/me when it arrives after mount, until a field is edited', async () => {
    signInWith({})
    const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    renderCard(<BrandingCard />, qc)
    expect(screen.getByLabelText('Display name')).toHaveValue('')
    act(() => {
      qc.setQueryData(['me'], { id: 1, role: 'admin', business: { id: 1, name: 'Legal Ltd', display_name: 'Zuri', logo_url: null, default_wholesale_threshold: 30 } })
    })
    await waitFor(() => expect(screen.getByLabelText('Display name')).toHaveValue('Zuri'))
    expect(screen.getByLabelText('Default wholesale threshold')).toHaveValue(30)
  })
})

describe('PaymentMethodsCard', () => {
  const methods = [
    { id: 1, code: 'nmb', name: 'NMB', type: 'bank', is_active: true, sort_order: 1 },
    { id: 2, code: 'airtel', name: 'Airtel', type: 'mobile_money', is_active: true, sort_order: 2 },
    { id: 3, code: 'tigo', name: 'Tigo', type: 'mobile_money', is_active: false, sort_order: 3 },
  ]
  beforeEach(() => {
    localStorage.clear()
    vi.clearAllMocks()
    signInWith({})
    vi.mocked(paymentMethodsApi.list).mockResolvedValue({ data: { data: methods } } as never)
    vi.mocked(paymentMethodsApi.update).mockResolvedValue({ data: { data: methods[0] } } as never)
    vi.mocked(paymentMethodsApi.create).mockResolvedValue({ data: { data: methods[0] } } as never)
  })

  it('lists every method (incl. switched off) with type badges', async () => {
    renderCard(<PaymentMethodsCard />)
    const list = await screen.findByRole('list', { name: 'Payment methods' })
    expect(paymentMethodsApi.list).toHaveBeenCalledWith(true)
    expect(within(list).getAllByRole('listitem')).toHaveLength(3)
    expect(within(list).getAllByText('Mobile money', { selector: 'span' })).toHaveLength(2)
    expect(screen.getByRole('switch', { name: 'Tigo active' })).toHaveAttribute('aria-checked', 'false')
  })

  it('adds, renames, reorders and switches methods', async () => {
    const user = userEvent.setup()
    renderCard(<PaymentMethodsCard />)
    await screen.findByRole('list', { name: 'Payment methods' })

    await user.type(screen.getByLabelText('New payment method name'), 'M-Pesa')
    await user.click(screen.getByRole('button', { name: /Add method/ }))
    await waitFor(() => expect(paymentMethodsApi.create).toHaveBeenCalledWith({ name: 'M-Pesa', type: 'mobile_money' }))

    const name = screen.getByLabelText('Name of NMB')
    await user.clear(name)
    await user.type(name, 'NMB Bank')
    await user.click(screen.getByRole('button', { name: 'Rename' }))
    await waitFor(() => expect(paymentMethodsApi.update).toHaveBeenCalledWith(1, { name: 'NMB Bank' }))

    await user.click(screen.getByRole('button', { name: 'Move Airtel up' }))
    await waitFor(() => expect(paymentMethodsApi.update).toHaveBeenCalledWith(1, { sort_order: 2 }))
    expect(paymentMethodsApi.update).toHaveBeenCalledWith(2, { sort_order: 1 })

    await user.click(screen.getByRole('switch', { name: 'Tigo active' }))
    await waitFor(() => expect(paymentMethodsApi.update).toHaveBeenCalledWith(3, { is_active: true }))
  })

  it('shows payment_method_in_use and last_payment_method messages', async () => {
    const user = userEvent.setup()
    renderCard(<PaymentMethodsCard />)
    await screen.findByRole('list', { name: 'Payment methods' })

    vi.mocked(paymentMethodsApi.update).mockRejectedValueOnce({
      isAxiosError: true,
      response: { status: 422, data: { code: 'payment_method_in_use', message: 'This method has sales, so its type cannot change.' } },
    })
    await user.selectOptions(screen.getByLabelText('Type of NMB'), 'cash')
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('This method has sales, so its type cannot change.'))
    expect(paymentMethodsApi.update).toHaveBeenCalledWith(1, { type: 'cash' })

    vi.mocked(paymentMethodsApi.update).mockRejectedValueOnce({
      isAxiosError: true,
      response: { status: 422, data: { code: 'last_payment_method', message: 'At least one payment method must stay active.' } },
    })
    await user.click(screen.getByRole('switch', { name: 'NMB active' }))
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('At least one payment method must stay active.'))
  })
})
