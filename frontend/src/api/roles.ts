import api from '@/lib/axios'
import type { ApiResponse, BaseRole } from '@/types'

/** A business role (GET /roles). `locked` is true only for the built-in Administrator. */
export interface BusinessRole {
  id: number
  name: string
  base_role: BaseRole
  is_builtin: boolean
  locked: boolean
  permissions: string[]
  users_count: number
}

export interface PermissionDef {
  key: string
  label: string
  group: string
  allowed_bases: BaseRole[]
  fixed_by_base: boolean
}

export interface BaseRoleDef {
  key: BaseRole
  label: string
  grantable: string[]
  fixed: string[]
}

/** GET /permissions: the catalogue the roles form is built from. */
export interface PermissionCatalogue {
  groups: string[]
  base_roles: BaseRoleDef[]
  permissions: PermissionDef[]
}

export interface RolePayload {
  name: string
  base_role: BaseRole
  permissions: string[]
}

export const rolesApi = {
  list: () => api.get<ApiResponse<BusinessRole[]>>('/roles'),
  catalogue: () => api.get<ApiResponse<PermissionCatalogue>>('/permissions'),
  create: (data: RolePayload) => api.post<ApiResponse<BusinessRole>>('/roles', data),
  update: (id: number, data: Partial<RolePayload>) => api.put<ApiResponse<BusinessRole>>(`/roles/${id}`, data),
  remove: (id: number) => api.delete<void>(`/roles/${id}`),
}

/** Keys that never work for the admin base (the backend also needs base seller), so the form hides them there. */
export const INERT_FOR_ADMIN = ['distributions.confirm', 'reconciliations.submit']

/** The base-role labels, for selects and badges. */
export const BASE_ROLE_LABEL: Record<BaseRole, string> = {
  admin: 'Administrator',
  store_keeper: 'Store Keeper',
  seller: 'Seller',
}
