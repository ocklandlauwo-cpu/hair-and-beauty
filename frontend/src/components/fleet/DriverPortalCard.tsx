import { useState } from 'react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { fleetApi, type DriverDetail } from '@/api/fleet'
import { apiErrorMessage, primaryButton, secondaryButton } from '@/components/platform/platformUi'
import { usePermissions } from '@/hooks/usePermissions'

/** Vehicle V7: the driver's portal access on the driver page. A new PIN is shown once, with the link. */
export default function DriverPortalCard({ driver }: { driver: DriverDetail }) {
  const qc = useQueryClient()
  const { can } = usePermissions()
  const canManage = can('drivers.manage')
  const [shown, setShown] = useState<{ pin: string; url: string } | null>(null)
  const portal = driver.portal

  const setPin = useMutation({
    mutationFn: () => fleetApi.setPortalPin(driver.id),
    onSuccess: res => {
      setShown({ pin: res.data.data.pin, url: `${window.location.origin}${res.data.data.portal_path}` })
      qc.invalidateQueries({ queryKey: ['drivers', driver.id] })
      qc.invalidateQueries({ queryKey: ['drivers'] })
    },
    onError: err => toast.error(apiErrorMessage(err, 'Could not set the PIN.')),
  })
  const turnOff = useMutation({
    mutationFn: () => fleetApi.disablePortal(driver.id),
    onSuccess: () => {
      setShown(null)
      qc.invalidateQueries({ queryKey: ['drivers', driver.id] })
      qc.invalidateQueries({ queryKey: ['drivers'] })
      toast.success('Driver portal turned off.')
    },
    onError: err => toast.error(apiErrorMessage(err, 'Could not turn the portal off.')),
  })

  const copy = (text: string) => { void navigator.clipboard?.writeText(text).then(() => toast.success('Copied.')) }

  return (
    <section aria-label="Driver portal" className="space-y-3 rounded-2xl border border-warm-200 bg-white p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="text-sm font-semibold text-gray-900">Driver portal</h2>
        <span className={`rounded-full px-2.5 py-0.5 text-xs font-medium ${portal?.enabled ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-600'}`}>
          {portal?.enabled ? 'On' : 'Off'}
        </span>
      </div>
      <p className="text-sm text-gray-600">
        The driver signs in on their phone with their phone number and a 6-digit PIN to see what they owe, their payments and receipts, and to ask for a pause or report an incident.
      </p>
      {portal?.enabled && (
        <p className="text-xs text-gray-500">
          PIN set {portal.pin_set_at?.slice(0, 10)}{portal.last_login_at ? ` · last signed in ${portal.last_login_at.slice(0, 10)}` : ' · not signed in yet'}
          {portal.locked_until ? ' · locked after wrong PINs (a new PIN unlocks it)' : ''}
        </p>
      )}
      {shown && (
        <div role="status" className="space-y-1 rounded-xl bg-amber-50 p-3 text-sm text-amber-900">
          <p>Give these to the driver now. The PIN is not shown again.</p>
          <p className="flex items-center gap-2">PIN: <strong className="font-mono text-lg tracking-widest">{shown.pin}</strong>
            <button type="button" onClick={() => copy(shown.pin)} className="text-xs underline">Copy</button></p>
          <p className="flex flex-wrap items-center gap-2 break-all">Link: <span className="font-mono">{shown.url}</span>
            <button type="button" onClick={() => copy(shown.url)} className="text-xs underline">Copy</button></p>
        </div>
      )}
      {canManage && (
        <div className="flex flex-wrap gap-2">
          <button type="button" disabled={setPin.isPending || driver.status !== 'active'} onClick={() => setPin.mutate()} className={primaryButton}>
            {portal?.enabled ? 'Reset PIN' : 'Set PIN'}
          </button>
          {portal?.enabled && (
            <button type="button" disabled={turnOff.isPending} onClick={() => { if (window.confirm('Turn off the portal for this driver? They are signed out.')) turnOff.mutate() }} className={secondaryButton}>
              Turn off
            </button>
          )}
          {driver.status !== 'active' && <p className="text-xs text-gray-500">Only an active driver can use the portal.</p>}
        </div>
      )}
    </section>
  )
}
