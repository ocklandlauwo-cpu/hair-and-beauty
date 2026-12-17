import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { businessApi } from '@/api/business'
import { authApi } from '@/api/auth'
import { useAuth } from '@/contexts/AuthContext'
import { apiErrorMessage } from '@/lib/utils'
import type { User } from '@/types'

const MAX = 10000

/** Vehicle contracts: the terms this business prints on its contract PDFs (it writes them; the system adds none). */
export default function ContractTermsCard() {
  const qc = useQueryClient()
  const { user } = useAuth()
  const { data: me } = useQuery<User>({
    queryKey: ['me'], queryFn: () => authApi.me().then(r => r.data.data), staleTime: 5 * 60_000, enabled: false,
  })
  const business = (me && user && me.id === user.id ? me.business : null) ?? user?.business
  const saved = business?.contract_terms ?? null

  const [sw, setSw] = useState(saved?.sw ?? '')
  const [en, setEn] = useState(saved?.en ?? '')
  useEffect(() => { setSw(saved?.sw ?? ''); setEn(saved?.en ?? '') }, [saved?.sw, saved?.en])

  const save = useMutation({
    mutationFn: () => businessApi.updateSettings({ contract_terms_sw: sw, contract_terms_en: en }),
    onSuccess: () => {
      const terms = { sw: sw.trim() || null, en: en.trim() || null }
      qc.setQueryData<User>(['me'], cur => (cur?.business ? { ...cur, business: { ...cur.business, contract_terms: terms } } : cur))
      void qc.invalidateQueries({ queryKey: ['me'] })
      toast.success('Contract terms saved.')
    },
    onError: err => toast.error(apiErrorMessage(err, 'Failed to save the contract terms.')),
  })

  const changed = sw !== (saved?.sw ?? '') || en !== (saved?.en ?? '')
  const area = 'block w-full rounded-md border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-1 focus:ring-primary-600'

  return (
    <section className="space-y-3 rounded-2xl border border-warm-200 bg-white p-6">
      <div>
        <h2 className="text-sm font-semibold text-gray-900">Contract terms</h2>
        <p className="text-xs text-gray-500">
          Printed under "Terms" on every rental and rent-to-own contract PDF, exactly as written here. The system adds no legal wording of its own,
          so have these checked by a lawyer before you use them.
        </p>
      </div>
      <div>
        <label htmlFor="ct-sw" className="mb-1 block text-xs font-medium text-gray-600">Masharti (Kiswahili)</label>
        <textarea id="ct-sw" rows={6} maxLength={MAX} value={sw} onChange={e => setSw(e.target.value)} className={area} />
        <p className="text-right text-xs text-gray-400">{sw.length.toLocaleString('en-US')} / {MAX.toLocaleString('en-US')}</p>
      </div>
      <div>
        <label htmlFor="ct-en" className="mb-1 block text-xs font-medium text-gray-600">Terms (English)</label>
        <textarea id="ct-en" rows={6} maxLength={MAX} value={en} onChange={e => setEn(e.target.value)} className={area} />
        <p className="text-right text-xs text-gray-400">{en.length.toLocaleString('en-US')} / {MAX.toLocaleString('en-US')}</p>
      </div>
      <button
        type="button"
        disabled={!changed || save.isPending}
        onClick={() => save.mutate()}
        className="rounded-md bg-primary-600 px-4 h-9 text-sm font-medium text-white hover:bg-primary-700 disabled:opacity-50"
      >
        {save.isPending ? 'Saving…' : 'Save terms'}
      </button>
    </section>
  )
}
