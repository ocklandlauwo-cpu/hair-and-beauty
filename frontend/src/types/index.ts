export type Role = 'admin' | 'store_keeper' | 'seller' | 'super_admin'

export type AccessStatus = 'inactive' | 'trial' | 'active' | 'grace' | 'read_only'

export interface BusinessAccess {
  status: AccessStatus
  ends_at: string | null
  grace_ends_at: string | null
  days_left: number | null
}

export interface User {
  id: number
  name: string
  email: string
  phone?: string | null
  role: Role
  location_id: number | null
  is_active: boolean
  business?: { id: number; name: string; access?: BusinessAccess } | null
  impersonation?: { expires_at: string } | null
  created_at: string
  updated_at: string
}

export interface ApiResponse<T> {
  data: T
  message?: string
}

export interface PaginatedResponse<T> {
  data: T[]
  meta: {
    current_page: number
    last_page: number
    per_page: number
    total: number
  }
}

export interface ApiError {
  message: string
  errors?: Record<string, string[]>
}
