import { createContext, useContext, useState } from 'react'
import { Navigate, NavLink, Outlet, useNavigate, useParams } from 'react-router-dom'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarDays, FileText, Home, LogOut, MessageSquareWarning } from 'lucide-react'
import {
  clearSession, portalApi, portalError, readSession, saveSession,
  type PortalAgreement, type PortalPayment, type PortalPeriod,
} from './portalApi'
import { money, useT, type WordKey } from './i18n'

/* Vehicle V7: the driver portal (mobile-first). Every screen reads only the signed-in driver's data. */

type T = (key: WordKey) => string
const LangContext = createContext<{ t: T; toggle: () => void } | null>(null)
function usePortalT() {
  const ctx = useContext(LangContext)
  if (!ctx) throw new Error('usePortalT outside the portal layout')
  return ctx
}

const input = 'block w-full rounded-xl border border-gray-300 bg-white px-3 h-11 text-base focus:outline-none focus:ring-2 focus:ring-primary-500'
const button = 'w-full rounded-xl bg-primary-600 h-11 text-base font-semibold text-white hover:bg-primary-700 disabled:opacity-50'

function darToday(): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Dar_es_Salaam', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
}

// ── Login ─────────────────────────────────────────────────────────────────

export function PortalLogin() {
  const { slug = '' } = useParams()
  const navigate = useNavigate()
  const { t, toggle } = useT()
  const [phone, setPhone] = useState('')
  const [pin, setPin] = useState('')
  const [error, setError] = useState<string | null>(null)

  const session = readSession()
  const login = useMutation({
    mutationFn: () => portalApi.login({ business: slug, phone: phone.trim(), pin: pin.trim() }),
    onSuccess: res => {
      saveSession({ token: res.data.data.token, slug, driver: res.data.data.driver, business: res.data.data.business })
      navigate(`/driver/${slug}/home`, { replace: true })
    },
    onError: err => setError(portalError(err, 'Could not sign in.')),
  })

  if (session && session.slug === slug) return <Navigate to={`/driver/${slug}/home`} replace />

  return (
    <div className="flex min-h-screen items-center justify-center bg-warm-50 px-4">
      <form
        onSubmit={e => { e.preventDefault(); setError(null); login.mutate() }}
        className="w-full max-w-sm space-y-4 rounded-2xl border border-warm-200 bg-white p-6 shadow-sm"
      >
        <div className="flex items-center justify-between">
          <h1 className="text-lg font-semibold text-gray-900">{t('portalTitle')}</h1>
          <button type="button" onClick={toggle} className="text-sm text-primary-700 hover:underline">{t('language')}</button>
        </div>
        <label className="block text-sm text-gray-700">{t('phone')}
          <input aria-label={t('phone')} type="tel" inputMode="tel" autoComplete="tel" value={phone} onChange={e => setPhone(e.target.value)} className={`${input} mt-1`} required />
        </label>
        <label className="block text-sm text-gray-700">{t('pin')}
          <input aria-label={t('pin')} type="password" inputMode="numeric" autoComplete="one-time-code" maxLength={6} value={pin} onChange={e => setPin(e.target.value)} className={`${input} mt-1`} required />
        </label>
        {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
        <button type="submit" disabled={login.isPending} className={button}>{login.isPending ? t('signingIn') : t('signIn')}</button>
        <p className="text-center text-xs text-gray-500">{t('pinHelp')}</p>
      </form>
    </div>
  )
}

// ── Layout ────────────────────────────────────────────────────────────────

export function PortalLayout() {
  const { slug = '' } = useParams()
  const navigate = useNavigate()
  const qc = useQueryClient()
  const { t, toggle } = useT()
  const session = readSession()

  if (!session || session.slug !== slug) return <Navigate to={`/driver/${slug}`} replace />

  const signOut = async () => {
    try { await portalApi.logout() } catch { /* the session ends either way */ }
    clearSession()
    qc.removeQueries({ queryKey: ['portal'] })
    navigate(`/driver/${slug}`, { replace: true })
  }

  const tabs: { to: string; label: string; icon: typeof Home }[] = [
    { to: 'home', label: t('home'), icon: Home },
    { to: 'schedule', label: t('schedule'), icon: CalendarDays },
    { to: 'payments', label: t('payments'), icon: FileText },
    { to: 'requests', label: t('requests'), icon: MessageSquareWarning },
  ]

  return (
    <LangContext.Provider value={{ t, toggle }}>
      <div className="min-h-screen bg-warm-50 pb-20">
        <header className="flex items-center justify-between gap-2 border-b border-warm-200 bg-white px-4 py-3">
          <div className="flex min-w-0 items-center gap-2">
            {session.business.logo_url && <img src={session.business.logo_url} alt="" className="h-8 w-8 rounded object-contain" />}
            <div className="min-w-0">
              <p className="truncate text-sm font-semibold text-gray-900">{session.business.name}</p>
              <p className="truncate text-xs text-gray-500">{session.driver.full_name}</p>
            </div>
          </div>
          <div className="flex items-center gap-3">
            <button type="button" onClick={toggle} className="text-sm text-primary-700">{t('language')}</button>
            <button type="button" onClick={() => void signOut()} aria-label={t('signOut')} className="text-gray-500"><LogOut size={18} /></button>
          </div>
        </header>
        <main className="mx-auto max-w-xl space-y-4 p-4"><Outlet /></main>
        <nav className="fixed inset-x-0 bottom-0 grid grid-cols-4 border-t border-warm-200 bg-white">
          {tabs.map(tab => (
            <NavLink key={tab.to} to={tab.to}
              className={({ isActive }) => `flex flex-col items-center gap-0.5 py-2 text-xs ${isActive ? 'text-primary-700 font-semibold' : 'text-gray-500'}`}>
              <tab.icon size={20} />{tab.label}
            </NavLink>
          ))}
        </nav>
      </div>
    </LangContext.Provider>
  )
}

// ── Home ──────────────────────────────────────────────────────────────────

function useOverview() {
  return useQuery({ queryKey: ['portal', 'overview'], queryFn: () => portalApi.overview().then(r => r.data.data) })
}

function AgreementCard({ a }: { a: PortalAgreement }) {
  const { t } = usePortalT()
  const owe = a.totals.arrears
  const ahead = a.totals.credit
  return (
    <section aria-label={a.vehicle?.plate_number ?? t('vehicle')} className="space-y-3 rounded-2xl border border-warm-200 bg-white p-4">
      <div className="flex items-baseline justify-between">
        <p className="text-base font-semibold text-gray-900">{a.vehicle?.plate_number ?? '—'}</p>
        {a.status === 'ended' && <span className="text-xs text-gray-500">{t('ended')}</span>}
      </div>
      {a.rent && <p className="text-sm text-gray-600">{t('rent')}: {money(a.rent.amount)} {a.rent.frequency === 'daily' ? t('perDay') : a.rent.frequency === 'monthly' ? t('perMonth') : t('perWeek')}</p>}
      <div className={`rounded-xl p-3 ${owe > 0 ? 'bg-red-50' : 'bg-green-50'}`}>
        {owe > 0 ? (
          <>
            <p className="text-xs text-red-700">{t('owe')}</p>
            <p className="text-2xl font-bold text-red-700">{money(owe)}</p>
            {a.totals.days_overdue > 0 && <p className="text-xs text-red-700">{a.totals.days_overdue} {t('daysOverdue')}</p>}
          </>
        ) : ahead > 0 ? (
          <>
            <p className="text-xs text-green-800">{t('ahead')}</p>
            <p className="text-2xl font-bold text-green-800">{money(ahead)}</p>
          </>
        ) : (
          <p className="text-lg font-semibold text-green-800">{t('clear')}</p>
        )}
      </div>
      {a.next_due && a.status === 'active' && (
        <p className="text-sm text-gray-700">{t('nextDue')}: <strong>{money(a.next_due.amount - a.next_due.paid)}</strong> · {a.next_due.due_on}</p>
      )}
      <p className="text-sm text-gray-600">{t('paid')}: {money(a.totals.paid)}</p>
      {a.contract && (
        <div className="rounded-xl bg-primary-50 p-3">
          <p className="text-xs text-primary-800">{a.contract.paid_off ? t('paidOff') : t('toOwn')}</p>
          {!a.contract.paid_off && <p className="text-xl font-bold text-primary-800">{money(a.contract.remaining)}</p>}
          <p className="text-xs text-primary-800">{t('ownedTotal')}: {money(a.contract.total)}{a.contract.expected_payoff_on ? ` · ${t('payoffBy')} ${a.contract.expected_payoff_on}` : ''}</p>
        </div>
      )}
      {a.pending.count > 0 && <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('pendingPayments')}: {money(a.pending.amount)} ({a.pending.count})</p>}
    </section>
  )
}

export function PortalHome() {
  const { t } = usePortalT()
  const { data, isLoading } = useOverview()
  if (isLoading) return <p className="text-sm text-gray-500">…</p>
  if (!data || data.length === 0) return <p className="text-sm text-gray-600">{t('noAgreement')}</p>
  return <>{data.map(a => <AgreementCard key={a.id} a={a} />)}</>
}

// ── Schedule ──────────────────────────────────────────────────────────────

export function PortalSchedule() {
  const { t } = usePortalT()
  const { data: agreements } = useOverview()
  const [picked, setPicked] = useState<number | null>(null)
  const id = picked ?? agreements?.[0]?.id ?? null
  const { data: periods } = useQuery({
    queryKey: ['portal', 'schedule', id],
    queryFn: () => portalApi.schedule(id!).then(r => r.data.data),
    enabled: id !== null,
  })
  const tone: Record<PortalPeriod['status'], string> = {
    paid: 'text-green-700', partial: 'text-amber-700', unpaid: 'text-red-600', paused: 'text-gray-500', current: 'text-primary-700',
  }

  if (agreements && agreements.length === 0) return <p className="text-sm text-gray-600">{t('noAgreement')}</p>
  return (
    <div className="space-y-3">
      {agreements && agreements.length > 1 && (
        <select aria-label={t('vehicle')} value={id ?? ''} onChange={e => setPicked(Number(e.target.value))} className={input}>
          {agreements.map(a => <option key={a.id} value={a.id}>{a.vehicle?.plate_number ?? a.id}</option>)}
        </select>
      )}
      <ul className="divide-y divide-warm-100 rounded-2xl border border-warm-200 bg-white">
        {(periods ?? []).map(p => (
          <li key={`${p.start}-${p.end}`} className="flex items-center justify-between gap-2 px-4 py-3 text-sm">
            <div>
              <p className="font-medium text-gray-900">{p.start === p.end ? p.start : `${p.start} – ${p.end}`}</p>
              <p className="text-xs text-gray-500">{t('due')} {money(p.due)} · {t('paid')} {money(p.paid)}</p>
            </div>
            <span className={`text-xs font-semibold ${tone[p.status]}`}>{t(`st_${p.status}` as WordKey)}</span>
          </li>
        ))}
      </ul>
    </div>
  )
}

// ── Payments ──────────────────────────────────────────────────────────────

async function openReceipt(p: PortalPayment) {
  const tab = window.open('', '_blank')
  try {
    const res = await portalApi.receipt(p.id)
    const url = URL.createObjectURL(new Blob([res.data], { type: 'application/pdf' }))
    if (tab) tab.location.href = url
    else window.location.assign(url)
  } catch {
    tab?.close()
  }
}

export function PortalPayments() {
  const { t } = usePortalT()
  const { data } = useQuery({ queryKey: ['portal', 'payments'], queryFn: () => portalApi.payments().then(r => r.data.data) })
  if (data && data.length === 0) return <p className="text-sm text-gray-600">{t('noPayments')}</p>
  return (
    <ul className="divide-y divide-warm-100 rounded-2xl border border-warm-200 bg-white">
      {(data ?? []).map(p => (
        <li key={p.id} className={`flex items-center justify-between gap-2 px-4 py-3 text-sm ${p.voided || p.status === 'rejected' ? 'text-gray-400 line-through' : ''}`}>
          <div>
            <p className="font-medium">{money(p.amount)}</p>
            <p className="text-xs text-gray-500">{p.paid_on} · {p.method}{p.reference ? ` · ${p.reference}` : ''}</p>
          </div>
          <div className="text-right">
            <p className="text-xs">{p.voided ? t('voided') : t(`pay_${p.status}` as WordKey)}</p>
            {p.receipt_no && p.status === 'approved' && !p.voided && (
              <button type="button" onClick={() => void openReceipt(p)} className="text-xs font-medium text-primary-700 underline">{t('receipt')} {p.receipt_no}</button>
            )}
          </div>
        </li>
      ))}
    </ul>
  )
}

// ── Requests ──────────────────────────────────────────────────────────────

function PauseForm({ agreements, onSent }: { agreements: PortalAgreement[]; onSent: () => void }) {
  const { t } = usePortalT()
  const today = darToday()
  const active = agreements.filter(a => a.status === 'active')
  const [agreementId, setAgreementId] = useState(active[0]?.id ?? 0)
  const [reason, setReason] = useState('')
  const [from, setFrom] = useState(today)
  const [to, setTo] = useState(today)
  const [notes, setNotes] = useState('')
  const [error, setError] = useState<string | null>(null)
  const send = useMutation({
    mutationFn: () => portalApi.requestPause({ agreement_id: agreementId, reason, starts_on: from, ends_on: to, notes: notes.trim() || null }),
    onSuccess: onSent,
    onError: err => setError(portalError(err, 'Error')),
  })
  if (active.length === 0) return null
  return (
    <form aria-label={t('pauseTitle')} onSubmit={e => { e.preventDefault(); setError(null); if (!reason) { setError(t('required')); return } send.mutate() }}
      className="space-y-3 rounded-2xl border border-warm-200 bg-white p-4">
      <h2 className="text-base font-semibold text-gray-900">{t('pauseTitle')}</h2>
      <p className="text-xs text-gray-500">{t('pauseHelp')}</p>
      {active.length > 1 && (
        <select aria-label={t('vehicle')} value={agreementId} onChange={e => setAgreementId(Number(e.target.value))} className={input}>
          {active.map(a => <option key={a.id} value={a.id}>{a.vehicle?.plate_number}</option>)}
        </select>
      )}
      <select aria-label={t('reason')} value={reason} onChange={e => setReason(e.target.value)} className={input}>
        <option value="">{t('choose')}</option>
        {(['illness', 'accident', 'breakdown', 'other'] as const).map(r => <option key={r} value={r}>{t(`r_${r}` as WordKey)}</option>)}
      </select>
      <div className="grid grid-cols-2 gap-2">
        <label className="text-sm text-gray-700">{t('from')}<input aria-label={t('from')} type="date" value={from} onChange={e => setFrom(e.target.value)} className={input} /></label>
        <label className="text-sm text-gray-700">{t('to')}<input aria-label={t('to')} type="date" value={to} onChange={e => setTo(e.target.value)} className={input} /></label>
      </div>
      <textarea aria-label={t('notes')} placeholder={t('notes')} rows={2} maxLength={500} value={notes} onChange={e => setNotes(e.target.value)} className={`${input} h-auto py-2`} />
      {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
      <button type="submit" disabled={send.isPending} className={button}>{t('send')}</button>
    </form>
  )
}

function IncidentForm({ onSent }: { onSent: () => void }) {
  const { t } = usePortalT()
  const today = darToday()
  const [type, setType] = useState('')
  const [date, setDate] = useState(today)
  const [location, setLocation] = useState('')
  const [description, setDescription] = useState('')
  const [error, setError] = useState<string | null>(null)
  const send = useMutation({
    mutationFn: () => portalApi.reportIncident({ type, occurred_on: date, location: location.trim() || null, description: description.trim() }),
    onSuccess: onSent,
    onError: err => setError(portalError(err, 'Error')),
  })
  return (
    <form aria-label={t('incidentTitle')} onSubmit={e => { e.preventDefault(); setError(null); if (!type || !description.trim()) { setError(t('required')); return } send.mutate() }}
      className="space-y-3 rounded-2xl border border-warm-200 bg-white p-4">
      <h2 className="text-base font-semibold text-gray-900">{t('incidentTitle')}</h2>
      <select aria-label={t('type')} value={type} onChange={e => setType(e.target.value)} className={input}>
        <option value="">{t('choose')}</option>
        {(['accident', 'breakdown', 'theft', 'other'] as const).map(i => <option key={i} value={i}>{t(`i_${i}` as WordKey)}</option>)}
      </select>
      <label className="block text-sm text-gray-700">{t('date')}<input aria-label={t('date')} type="date" value={date} max={today} onChange={e => setDate(e.target.value)} className={input} /></label>
      <input aria-label={t('location')} placeholder={t('location')} value={location} maxLength={200} onChange={e => setLocation(e.target.value)} className={input} />
      <textarea aria-label={t('whatHappened')} placeholder={t('whatHappened')} rows={3} maxLength={2000} value={description} onChange={e => setDescription(e.target.value)} className={`${input} h-auto py-2`} />
      {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
      <button type="submit" disabled={send.isPending} className={button}>{t('send')}</button>
    </form>
  )
}

export function PortalRequests() {
  const { t } = usePortalT()
  const qc = useQueryClient()
  const [notice, setNotice] = useState<string | null>(null)
  const [formKey, setFormKey] = useState(0)
  const { data: agreements } = useOverview()
  const { data: me } = useQuery({ queryKey: ['portal', 'me'], queryFn: () => portalApi.me().then(r => r.data.data) })
  const { data } = useQuery({ queryKey: ['portal', 'requests'], queryFn: () => portalApi.requests().then(r => r.data.data) })

  const sent = () => {
    qc.invalidateQueries({ queryKey: ['portal', 'requests'] })
    setNotice(t('sent'))
    setFormKey(k => k + 1)
  }

  const items = [
    ...(data?.suspensions ?? []).map(s => ({
      key: `s${s.id}`, title: `${t(`r_${s.reason}` as WordKey)} · ${s.starts_on} – ${s.ends_on}`,
      status: t(`req_${s.status}` as WordKey), note: s.decision_note ?? s.cancel_reason,
    })),
    ...(data?.incidents ?? []).filter(i => i.from_me).map(i => ({
      key: `i${i.id}`, title: `${t(`i_${i.type}` as WordKey) ?? i.type} · ${i.occurred_on}`,
      status: t(`inc_${i.status}` as WordKey), note: i.resolution,
    })),
  ]

  return (
    <div className="space-y-4">
      {notice && <p role="status" className="rounded-lg bg-green-50 px-3 py-2 text-sm text-green-800">{notice}</p>}
      {me && !me.writable && <p className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('readOnly')}</p>}
      {me?.writable !== false && agreements && <PauseForm key={`p${formKey}`} agreements={agreements} onSent={sent} />}
      {me?.writable !== false && <IncidentForm key={`i${formKey}`} onSent={sent} />}
      <section className="space-y-2">
        <h2 className="text-base font-semibold text-gray-900">{t('myRequests')}</h2>
        {items.length === 0 ? <p className="text-sm text-gray-600">{t('noRequests')}</p> : (
          <ul className="divide-y divide-warm-100 rounded-2xl border border-warm-200 bg-white">
            {items.map(i => (
              <li key={i.key} className="px-4 py-3 text-sm">
                <div className="flex items-center justify-between gap-2"><span>{i.title}</span><span className="text-xs font-semibold">{i.status}</span></div>
                {i.note && <p className="text-xs text-gray-500">{i.note}</p>}
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  )
}
