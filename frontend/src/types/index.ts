export type Role = 'admin' | 'store_keeper' | 'seller' | 'super_admin'

export interface User {
  id: number
  name: string
  email: string
  phone?: string | null
  role: Role
  location_id: number | null
  is_active: boolean
  business?: { id: number; name: string } | null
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
