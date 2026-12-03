/**
 * API errors whose message the caller already shows (inline or in its own toast). The global
 * 403 permission_denied toast in lib/axios skips these, so the user never sees the message twice.
 */
const shown = new WeakSet<object>()

export function markErrorShown(err: unknown): void {
  if (err && typeof err === 'object') shown.add(err)
}

export function wasErrorShown(err: unknown): boolean {
  return !!err && typeof err === 'object' && shown.has(err)
}
