import type { QueryClient } from '@tanstack/react-query'
import type { BusinessBrand } from '@/api/business'
import type { User } from '@/types'

/** Writes a settings/logo response into the shared ['me'] query so the header updates at once. */
export function applyBrand(qc: QueryClient, brand: BusinessBrand): void {
  qc.setQueryData<User>(['me'], (me) => me?.business
    ? {
        ...me,
        business: {
          ...me.business,
          display_name: brand.display_name || brand.name,
          logo_url: brand.logo_url,
          default_wholesale_threshold: brand.default_wholesale_threshold,
        },
      }
    : me)
  void qc.invalidateQueries({ queryKey: ['me'] })
}
