import { useRef, useState } from 'react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Copy, ImageUp, Trash2 } from 'lucide-react'
import { authApi } from '@/api/auth'
import { platformApi } from '@/api/platform'
import { LOGO_ACCEPT, LOGO_MAX_BYTES } from '@/api/business'
import { brandedLoginPath } from '@/lib/brandedLogin'
import { apiErrorMessage, secondaryButton } from './platformUi'

/** The business's own sign-in link (with Copy) and its logo, managed by the Super Admin. */
export default function LoginLinkCard({ businessId, slug }: { businessId: number; slug: string }) {
  const link = `${window.location.origin}${brandedLoginPath(slug)}`
  const fileRef = useRef<HTMLInputElement>(null)
  const [error, setError] = useState<string | null>(null)
  // The platform detail has no logo_url, so the current logo comes from the public endpoint
  // (404 for an inactive business: shown as no logo). Upload/remove answers replace it.
  const [logoOverride, setLogoOverride] = useState<string | null | undefined>(undefined)
  const { data: publicInfo } = useQuery({
    queryKey: ['public-business', slug],
    queryFn: () => authApi.publicBusiness(slug).then((r) => r.data.data),
    retry: false,
  })
  const logoUrl = logoOverride !== undefined ? logoOverride : publicInfo?.logo_url ?? null

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(link)
      toast.success('Login link copied.')
    } catch {
      toast.error('Could not copy. Select the link and copy it.')
    }
  }

  const upload = useMutation({
    mutationFn: (file: File) => platformApi.uploadBusinessLogo(businessId, file),
    onSuccess: (res) => { setLogoOverride(res.data.data.logo_url); toast.success('Logo updated.') },
    onError: (err) => setError(apiErrorMessage(err, 'Could not upload the logo.')),
  })
  const remove = useMutation({
    mutationFn: () => platformApi.removeBusinessLogo(businessId),
    onSuccess: () => { setLogoOverride(null); toast.success('Logo removed.') },
    onError: (err) => setError(apiErrorMessage(err, 'Could not remove the logo.')),
  })

  const onFile = (file: File | undefined) => {
    setError(null)
    if (!file) return
    if (file.size > LOGO_MAX_BYTES) { setError('The logo may be at most 1 MB.'); return }
    upload.mutate(file)
  }

  return (
    <section className="space-y-4 rounded-2xl border border-warm-200 bg-white p-5">
      <div className="space-y-2">
        <h2 className="text-sm font-semibold text-gray-900">Login link</h2>
        <div className="flex flex-wrap items-center gap-2">
          <code data-testid="login-link" className="min-w-0 flex-1 break-all rounded-lg bg-warm-50 px-3 py-2 text-xs text-gray-700">{link}</code>
          <button type="button" onClick={copy} className={`${secondaryButton} inline-flex items-center gap-1.5`}>
            <Copy size={14} /> Copy
          </button>
        </div>
        <p className="text-xs text-gray-500">Staff who sign in here see the business logo and name.</p>
      </div>

      <div className="flex items-center gap-4">
        <div className="flex h-14 w-14 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-warm-200 bg-warm-50">
          {logoUrl
            ? <img src={logoUrl} alt="Business logo" className="h-full w-full object-contain" />
            : <span className="text-xs text-gray-400">No logo</span>}
        </div>
        <div className="space-y-1">
          <div className="flex flex-wrap gap-2">
            <label className="inline-flex cursor-pointer items-center gap-1.5 rounded-md border border-gray-200 px-3 h-9 text-sm hover:bg-gray-50">
              <ImageUp size={14} /> {upload.isPending ? 'Uploading…' : 'Upload logo'}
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
              <button type="button" onClick={() => { setError(null); remove.mutate() }} disabled={remove.isPending}
                className="inline-flex items-center gap-1.5 rounded-md border border-gray-200 px-3 h-9 text-sm text-red-600 hover:bg-red-50 disabled:opacity-50">
                <Trash2 size={14} /> Remove logo
              </button>
            )}
          </div>
          <p className="text-xs text-gray-500">PNG, JPG, WebP or SVG, up to 1 MB.</p>
          {error && <p role="alert" className="text-xs text-red-600">{error}</p>}
        </div>
      </div>
    </section>
  )
}
