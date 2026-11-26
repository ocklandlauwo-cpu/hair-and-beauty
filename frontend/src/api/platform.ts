import api from '@/lib/axios'
import type { ApiResponse } from '@/types'

export interface PlatformBusiness {
  id: number
  name: string
  slug: string
  industry: string
  is_active: boolean
  users_count: number
}

export const platformApi = {
  businesses: () => api.get<ApiResponse<PlatformBusiness[]>>('/platform/businesses'),
}
