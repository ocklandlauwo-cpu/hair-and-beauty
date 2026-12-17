import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import QRCode from 'qrcode'
import { ShieldCheck } from 'lucide-react'
import { toast } from 'sonner'
import { authApi } from '@/api/auth'
import { Field, apiErrorMessage, inputClass, primaryButton, secondaryButton } from '@/components/platform/platformUi'

/** The 422 message for `field`, else a general message. */
function errorFor(err: unknown, field: string, fallback: string): string {
  const e = err as { response?: { status?: number; data?: { errors?: Record<string, string[]> } } }
  return e.response?.status === 422 ? (e.response.data?.errors?.[field]?.[0] ?? fallback) : apiErrorMessage(err, fallback)
}

function RecoveryCodes({ codes, onDone }: { codes: string[]; onDone: () => void }) {
  const text = codes.join('\n')
  const download = () => {
    const url = URL.createObjectURL(new Blob([`Biashara Kidigit recovery codes\nEach code works once.\n\n${text}\n`], { type: 'text/plain' }))
    const a = document.createElement('a')
    a.href = url
    a.download = 'biashara-kidigit-recovery-codes.txt'
    a.click()
    URL.revokeObjectURL(url)
  }
  return (
    <div className="space-y-3">
      <p className="text-sm text-gray-700">
        Keep these recovery codes somewhere safe. If you lose your phone, each code signs you in once. <strong>They are shown only now.</strong>
      </p>
      <ul aria-label="Recovery codes" className="grid grid-cols-2 gap-2 rounded-xl bg-warm-50 p-4 font-mono text-sm text-gray-900">
        {codes.map(c => <li key={c}>{c}</li>)}
      </ul>
      <div className="flex flex-wrap gap-2">
        <button type="button" className={secondaryButton} onClick={() => navigator.clipboard?.writeText(text).then(() => toast.success('Copied.'))}>Copy</button>
        <button type="button" className={secondaryButton} onClick={download}>Download</button>
        <button type="button" className={primaryButton} onClick={onDone}>I have saved them</button>
      </div>
    </div>
  )
}

/** Two-step login for the signed-in admin or super admin: set up, recovery codes, turn off. */
export default function TwoFactorPage() {
  const qc = useQueryClient()
  const status = useQuery({ queryKey: ['two-factor'], queryFn: () => authApi.twoFactorStatus().then(r => r.data.data) })
  const refresh = () => qc.invalidateQueries({ queryKey: ['two-factor'] })

  const [password, setPassword] = useState('')
  const [setup, setSetup] = useState<{ secret: string; otpauth_uri: string } | null>(null)
  const [qr, setQr] = useState<string | null>(null)
  const [code, setCode] = useState('')
  const [codes, setCodes] = useState<string[] | null>(null)
  const [action, setAction] = useState<'disable' | 'codes' | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    if (!setup) { setQr(null); return }
    QRCode.toDataURL(setup.otpauth_uri, { margin: 1, width: 192 }).then(setQr).catch(() => setQr(null))
  }, [setup])

  const reset = () => { setPassword(''); setCode(''); setError(null); setAction(null) }

  const start = useMutation({
    mutationFn: () => authApi.twoFactorSetup(password).then(r => r.data.data),
    onSuccess: d => { setSetup(d); setPassword(''); setError(null) },
    onError: err => setError(errorFor(err, 'password', 'Could not start the set-up.')),
  })
  const confirm = useMutation({
    mutationFn: () => authApi.twoFactorConfirm(code.trim()).then(r => r.data.data),
    onSuccess: d => { setCodes(d.recovery_codes); setSetup(null); setCode(''); setError(null); refresh() },
    onError: err => setError(errorFor(err, 'code', 'Could not turn on two-step login.')),
  })
  const newCodes = useMutation({
    mutationFn: () => authApi.twoFactorRecoveryCodes(password).then(r => r.data.data),
    onSuccess: d => { setCodes(d.recovery_codes); reset(); refresh() },
    onError: err => setError(errorFor(err, 'password', 'Could not make new recovery codes.')),
  })
  const disable = useMutation({
    mutationFn: () => authApi.twoFactorDisable(password),
    onSuccess: () => { reset(); refresh(); toast.success('Two-step login is off.') },
    onError: err => setError(errorFor(err, 'password', 'Could not turn off two-step login.')),
  })

  const s = status.data

  return (
    <div className="mx-auto max-w-2xl space-y-4">
      <div>
        <h1 className="flex items-center gap-2 text-xl font-bold text-gray-900"><ShieldCheck size={20} /> Two-step login</h1>
        <p className="mt-1 text-sm text-gray-500">
          Signing in needs your password and a code from an authenticator app on your phone (Google Authenticator, Microsoft Authenticator or Authy).
        </p>
      </div>

      <section className="space-y-4 rounded-2xl border border-warm-200 bg-white p-5">
        {status.isLoading && <p className="text-sm text-gray-500">Loading…</p>}
        {status.isError && <p className="text-sm text-red-600">Could not load your two-step login settings.</p>}

        {codes && <RecoveryCodes codes={codes} onDone={() => setCodes(null)} />}

        {!codes && s && !s.allowed && (
          <p className="text-sm text-gray-600">Two-step login is available to admins.</p>
        )}

        {!codes && s?.allowed && !s.enabled && !setup && (
          <form className="space-y-3" onSubmit={e => { e.preventDefault(); start.mutate() }}>
            <p className="text-sm text-gray-700"><span className="font-semibold text-gray-900">Off.</span> Turn it on to protect your account if your password is ever leaked.</p>
            <Field id="tf-password" label="Your password" error={error ?? undefined}>
              <input id="tf-password" type="password" autoComplete="current-password" value={password} onChange={e => setPassword(e.target.value)} className={inputClass} />
            </Field>
            <button type="submit" className={primaryButton} disabled={!password || start.isPending}>{start.isPending ? 'Starting…' : 'Turn on'}</button>
          </form>
        )}

        {!codes && setup && (
          <form className="space-y-4" onSubmit={e => { e.preventDefault(); confirm.mutate() }}>
            <ol className="list-decimal space-y-1 pl-5 text-sm text-gray-700">
              <li>Open your authenticator app and add an account.</li>
              <li>Scan this QR code, or type the key.</li>
              <li>Enter the 6-digit code the app shows.</li>
            </ol>
            <div className="flex flex-wrap items-center gap-4">
              {qr ? <img src={qr} alt="QR code for your authenticator app" width={192} height={192} className="rounded-lg border border-warm-200" /> : <div className="h-48 w-48 rounded-lg bg-warm-50" />}
              <div className="min-w-0 space-y-1">
                <p className="text-xs font-medium text-gray-500">Key</p>
                <p className="break-all font-mono text-sm text-gray-900" aria-label="Set-up key">{setup.secret.replace(/(.{4})/g, '$1 ').trim()}</p>
              </div>
            </div>
            <Field id="tf-code" label="Code from the app" error={error ?? undefined}>
              <input id="tf-code" inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={code} onChange={e => setCode(e.target.value)} className={inputClass} />
            </Field>
            <div className="flex gap-2">
              <button type="button" className={secondaryButton} onClick={() => { setSetup(null); setError(null); setCode('') }}>Cancel</button>
              <button type="submit" className={primaryButton} disabled={code.trim().length < 6 || confirm.isPending}>{confirm.isPending ? 'Checking…' : 'Turn on'}</button>
            </div>
          </form>
        )}

        {!codes && s?.enabled && (
          <div className="space-y-3">
            <p className="text-sm text-gray-700">
              <span className="font-semibold text-green-700">On.</span> Recovery codes left: <span className="font-semibold">{s.recovery_codes_left}</span>
              {s.recovery_codes_left <= 3 && <span className="text-amber-700"> — make new ones soon.</span>}
            </p>
            {action === null ? (
              <div className="flex flex-wrap gap-2">
                <button type="button" className={secondaryButton} onClick={() => { reset(); setAction('codes') }}>New recovery codes</button>
                <button type="button" className={secondaryButton} onClick={() => { reset(); setAction('disable') }}>Turn off</button>
              </div>
            ) : (
              <form className="space-y-3" onSubmit={e => { e.preventDefault(); (action === 'disable' ? disable : newCodes).mutate() }}>
                <Field id="tf-confirm-password" label={action === 'disable' ? 'Your password, to turn it off' : 'Your password, to make new codes (the old ones stop working)'} error={error ?? undefined}>
                  <input id="tf-confirm-password" type="password" autoComplete="current-password" value={password} onChange={e => setPassword(e.target.value)} className={inputClass} />
                </Field>
                <div className="flex gap-2">
                  <button type="button" className={secondaryButton} onClick={reset}>Cancel</button>
                  <button type="submit" className={primaryButton} disabled={!password || disable.isPending || newCodes.isPending}>
                    {action === 'disable' ? 'Turn off' : 'Make new codes'}
                  </button>
                </div>
              </form>
            )}
          </div>
        )}
      </section>
    </div>
  )
}
