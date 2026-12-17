import { useState } from 'react'

/** Driver portal words, Swahili first (drivers' language; V3 SMS is Swahili), English on request. */

export type Lang = 'sw' | 'en'
const LANG_KEY = 'driver_lang'

const WORDS = {
  sw: {
    signIn: 'Ingia', phone: 'Namba ya simu', pin: 'PIN (namba 6)', signingIn: 'Inaingia…', signOut: 'Toka',
    portalTitle: 'Huduma kwa dereva', pinHelp: 'Huna PIN? Omba ofisini.',
    home: 'Mwanzo', schedule: 'Ratiba', payments: 'Malipo', requests: 'Maombi',
    vehicle: 'Chombo', rent: 'Kodi', perDay: 'kwa siku', perWeek: 'kwa wiki', perMonth: 'kwa mwezi',
    owe: 'Deni lako', ahead: 'Umelipa mbele', clear: 'Huna deni', daysOverdue: 'siku zimepita',
    nextDue: 'Malipo yajayo', paid: 'Umelipa', pendingPayments: 'Malipo yanasubiri kuthibitishwa',
    noAgreement: 'Huna mkataba wa kodi kwa sasa.', ended: 'Umeisha',
    due: 'Kiasi', status: 'Hali', period: 'Kipindi',
    st_paid: 'Imelipwa', st_partial: 'Sehemu', st_unpaid: 'Haijalipwa', st_paused: 'Imesimamishwa', st_current: 'Inaendelea',
    pay_pending: 'Inasubiri', pay_approved: 'Imethibitishwa', pay_rejected: 'Imekataliwa', voided: 'Imefutwa',
    receipt: 'Risiti', noPayments: 'Hakuna malipo bado.',
    pauseTitle: 'Omba kusimamisha kodi', pauseHelp: 'Ofisi itakubali au kukataa ombi lako.',
    reason: 'Sababu', from: 'Kuanzia', to: 'Hadi', notes: 'Maelezo (si lazima)', send: 'Tuma',
    r_illness: 'Ugonjwa', r_accident: 'Ajali', r_breakdown: 'Kuharibika', r_other: 'Nyingine',
    incidentTitle: 'Ripoti tukio', type: 'Tukio', date: 'Tarehe', location: 'Mahali (si lazima)', whatHappened: 'Nini kilitokea',
    i_accident: 'Ajali', i_breakdown: 'Kuharibika', i_theft: 'Wizi', i_other: 'Nyingine',
    myRequests: 'Maombi yangu', noRequests: 'Hakuna maombi bado.',
    req_pending: 'Inasubiri', req_approved: 'Imekubaliwa', req_rejected: 'Imekataliwa', req_cancelled: 'Imesitishwa',
    inc_open: 'Wazi', inc_resolved: 'Imemalizika',
    sent: 'Ombi limetumwa.', readOnly: 'Akaunti ya biashara iko katika hali ya kusoma tu.', choose: 'Chagua…',
    required: 'Jaza sehemu hii.', language: 'English',
    toOwn: 'Kiasi kilichobaki ili umiliki', ownedTotal: 'Bei ya mkataba', paidOff: 'Umelipa mkataba wote', payoffBy: 'Utamaliza karibu',
  },
  en: {
    signIn: 'Sign in', phone: 'Phone number', pin: 'PIN (6 digits)', signingIn: 'Signing in…', signOut: 'Sign out',
    portalTitle: 'Driver portal', pinHelp: 'No PIN? Ask the office.',
    home: 'Home', schedule: 'Schedule', payments: 'Payments', requests: 'Requests',
    vehicle: 'Vehicle', rent: 'Rent', perDay: 'per day', perWeek: 'per week', perMonth: 'per month',
    owe: 'You owe', ahead: 'Paid ahead', clear: 'Nothing owed', daysOverdue: 'days overdue',
    nextDue: 'Next payment', paid: 'Paid', pendingPayments: 'Payments waiting for approval',
    noAgreement: 'You have no rent agreement at the moment.', ended: 'Ended',
    due: 'Due', status: 'Status', period: 'Period',
    st_paid: 'Paid', st_partial: 'Part paid', st_unpaid: 'Unpaid', st_paused: 'Paused', st_current: 'Current',
    pay_pending: 'Pending', pay_approved: 'Approved', pay_rejected: 'Rejected', voided: 'Voided',
    receipt: 'Receipt', noPayments: 'No payments yet.',
    pauseTitle: 'Ask to pause rent', pauseHelp: 'The office will approve or reject your request.',
    reason: 'Reason', from: 'From', to: 'To', notes: 'Notes (optional)', send: 'Send',
    r_illness: 'Illness', r_accident: 'Accident', r_breakdown: 'Breakdown', r_other: 'Other',
    incidentTitle: 'Report an incident', type: 'What happened', date: 'Date', location: 'Location (optional)', whatHappened: 'Describe it',
    i_accident: 'Accident', i_breakdown: 'Breakdown', i_theft: 'Theft', i_other: 'Other',
    myRequests: 'My requests', noRequests: 'No requests yet.',
    req_pending: 'Pending', req_approved: 'Approved', req_rejected: 'Rejected', req_cancelled: 'Cancelled',
    inc_open: 'Open', inc_resolved: 'Resolved',
    sent: 'Request sent.', readOnly: 'The business account is read-only.', choose: 'Choose…',
    required: 'Fill in this field.', language: 'Kiswahili',
    toOwn: 'Remaining to own', ownedTotal: 'Contract total', paidOff: 'Contract fully paid', payoffBy: 'Expected to finish around',
  },
} as const

export type WordKey = keyof typeof WORDS.sw

export function readLang(): Lang {
  return localStorage.getItem(LANG_KEY) === 'en' ? 'en' : 'sw'
}

export function useT() {
  const [lang, setLangState] = useState<Lang>(readLang)
  const t = (key: WordKey): string => WORDS[lang][key] ?? key
  const toggle = () => {
    const next: Lang = lang === 'sw' ? 'en' : 'sw'
    localStorage.setItem(LANG_KEY, next)
    setLangState(next)
  }
  return { t, lang, toggle }
}

export function money(n: number | null | undefined): string {
  return `TZS ${Math.round(n ?? 0).toLocaleString('en-US')}`
}
