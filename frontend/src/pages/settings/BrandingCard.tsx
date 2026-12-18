import { useEffect, useRef, useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ImageUp, Trash2 } from 'lucide-react'
import { businessApi, LOGO_ACCEPT, LOGO_MAX_BYTES, type BusinessBrand } from '@/api/business'
import { useBusinessBrand } from '@/hooks/useBusinessBrand'
import { useEntitlements } from '@/hooks/useEntitlements'
import { isRetailFamily } from '@/lib/businessType'
import { apiErrorMessage } from '@/components/platform/platformUi'
import { applyBrand } from './brandCache'

const input =
  'mt-1 block w-full rounded-md border border-gray-300 h-10 px-3 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'

/** Logo, display name and the default wholesale threshold for new products. */
export default function BrandingCard() {
  const qc = useQueryClient()
  const brand = useBusinessBrand()
  // The wholesale threshold is a retail setting.
  const retail = isRetailFamily(useEntitlements().businessType)
  // The latest server answer wins over the session copy until /auth/me refreshes.
  const [saved, setSaved] = useState<BusinessBrand | null>(null)
  const logoUrl = saved ? saved.logo_url : brand?.logoUrl ?? null
  const legalName = saved?.name ?? brand?.name ?? ''

  const [displayName, setDisplayName] = useState(() =>
    brand && brand.displayName !== brand.name ? brand.displayName : '')
  const [threshold, setThreshold] = useState(() => String(brand?.defaultWholesaleThreshold ?? 12))
  const [logoError, setLogoError] = useState<string | null>(null)
  // Follow fresh /auth/me data (e.g. it loads after mount) until the user edits a field.
  const [dirty, setDirty] = useState(false)
  const serverName = brand && brand.displayName !== brand.name ? brand.displayName : ''
  const serverThreshold = String(brand?.defaultWholesaleThreshold ?? 12)
  useEffect(() => {
    if (dirty) return
    setDisplayName(serverName)
    setThreshold(serverThreshold)
  }, [serverName, serverThreshold, dirty])
  const fileRef = useRef<HTMLInputElement>(null)

  const onBrand = (b: BusinessBrand) => { setSaved(b); applyBrand(qc, b) }

  const upload = useMutation({
    mutationFn: (file: File) => businessApi.uploadLogo(file),
    onSuccess: (res) => { onBrand(res.data.data); toast.success('Logo updated.') },
    // invalid_logo (content check) or errors.logo (type/size) carry the message to show.
    onError: (err) => setLogoError(apiErrorMessage(err, 'Could not upload the logo.')),
  })
  const remove = useMutation({
    mutationFn: () => businessApi.removeLogo(),
    onSuccess: (res) => { onBrand(res.data.data); toast.success('Logo removed.') },
    onError: (err) => setLogoError(apiErrorMessage(err, 'Could not remove the logo.')),
  })
  const save = useMutation({
    mutationFn: () => businessApi.updateSettings({
      display_name: displayName.trim() === '' ? null : displayName.trim(),
      ...(retail ? { default_wholesale_threshold: Number(threshold) } : {}),
    }),
    onSuccess: (res) => {
      if (res.data.data.business) onBrand(res.data.data.business)
      setDirty(false)
      toast.success('Settings saved.')
    },
    onError: (err) => toast.error(apiErrorMessage(err, 'Failed to save settings.')),
  })

  const onFile = (file: File | undefined) => {
    setLogoError(null)
    if (!file) return
    if (file.size > LOGO_MAX_BYTES) {
      setLogoError('The logo may be at most 1 MB.')
      return
    }
    upload.mutate(file)
  }

  const thresholdNum = Number(threshold)
  const thresholdValid = !retail || Number.isInteger(thresholdNum) && thresholdNum >= 1 && thresholdNum <= 10000

  return (
    <section className="space-y-5 rounded-2xl border border-warm-200 bg-white p-6">
      <h2 className="text-sm font-semibold text-gray-900">Business identity</h2>

      <div className="flex items-center gap-4">
        <div className="flex h-16 w-16 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-warm-200 bg-warm-50">
          {logoUrl
            ? <img src={logoUrl} alt="Business logo" className="h-full w-full object-contain" />
            : <span className="text-lg font-bold text-gray-400">{(displayName || legalName).charAt(0).toUpperCase()}</span>}
        </div>
        <div className="space-y-2">
          <div className="flex flex-wrap gap-2">
            <label className="inline-flex cursor-pointer items-center gap-1.5 rounded-md border border-gray-200 px-3 h-9 text-sm hover:bg-gray-50">
              <ImageUp size={14} />
              {upload.isPending ? 'Uploading…' : logoUrl ? 'Replace logo' : 'Upload logo'}
              <input
                ref={fileRef}
                type="file"
                accept={LOGO_ACCEPT}
                aria-label="Logo file"
                className="sr-only"
                disabled={upload.isPending}
                onChange={(e) => { onFile(e.target.files?.[0]); if (fileRef.current) fileRef.current.value = '' }}
              />
            </label>
            {logoUrl && (
              <button
                type="button"
                onClick={() => { setLogoError(null); remove.mutate() }}
                disabled={remove.isPending}
                className="inline-flex items-center gap-1.5 rounded-md border border-gray-200 px-3 h-9 text-sm text-red-600 hover:bg-red-50 disabled:opacity-50"
              >
                <Trash2 size={14} /> Remove logo
              </button>
            )}
          </div>
          <p className="text-xs text-gray-500">PNG, JPG, WebP or SVG, up to 1 MB. Shown in the app, on the sign-in page and on reports.</p>
          {logoError && <p role="alert" className="text-xs text-red-600">{logoError}</p>}
        </div>
      </div>

      <form
        onSubmit={(e) => { e.preventDefault(); save.mutate() }}
        className="grid grid-cols-1 gap-4 sm:grid-cols-2"
      >
        <div>
          <label htmlFor="bs-display-name" className="block text-sm font-medium text-gray-700">Display name</label>
          <input id="bs-display-name" value={displayName} maxLength={100} placeholder={legalName}
            onChange={(e) => { setDirty(true); setDisplayName(e.target.value) }} className={input} />
          <p className="mt-1 text-xs text-gray-400">Leave blank to use the registered name.</p>
        </div>
        {retail && <div>
          <label htmlFor="bs-threshold" className="block text-sm font-medium text-gray-700">Default wholesale threshold</label>
          <input id="bs-threshold" type="number" min={1} max={10000} value={threshold}
            onChange={(e) => { setDirty(true); setThreshold(e.target.value) }} className={input} />
          <p className="mt-1 text-xs text-gray-400">Quantity from which new products sell at the wholesale price.</p>
        </div>}
        <div className="sm:col-span-2">
          <button
            type="submit"
            disabled={save.isPending || !thresholdValid}
            className="rounded-md bg-primary-600 px-6 h-10 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50"
          >
            {save.isPending ? 'Saving…' : 'Save identity'}
          </button>
        </div>
      </form>
    </section>
  )
}
