import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { platformApi, type CreateEntryPayload } from '@/api/platform'

/** Refreshes one business's detail and the businesses list after a change. */
export function useInvalidateBusiness(businessId: number) {
  const qc = useQueryClient()
  return () => {
    qc.invalidateQueries({ queryKey: ['platform', 'business', businessId] })
    qc.invalidateQueries({ queryKey: ['platform', 'businesses'] })
  }
}

/** Records a payment, add-on or extension, then refreshes and closes. */
export function useEntryMutation(businessId: number, opts: { success: string; onDone: () => void; onError: (err: unknown) => void }) {
  const invalidate = useInvalidateBusiness(businessId)
  return useMutation({
    mutationFn: (payload: CreateEntryPayload) => platformApi.createEntry(businessId, payload),
    onSuccess: () => {
      invalidate()
      toast.success(opts.success)
      opts.onDone()
    },
    onError: opts.onError,
  })
}
