import api from '@/lib/axios'

/** Suppliers (Settings), picked on the purchase form. */
export interface Supplier {
  id: number
  name: string
  contact_phone: string | null
  location: string | null
  is_active: boolean
  /** Only for suppliers.manage: purchases recorded from this supplier. */
  purchases_count?: number
}

export interface SupplierPayload {
  name: string
  contact_phone?: string | null
  location?: string | null
  is_active?: boolean
}

export const suppliersApi = {
  list: (activeOnly = false) => api.get<{ data: Supplier[] }>('/suppliers', { params: activeOnly ? { active: 1 } : undefined }),
  create: (data: SupplierPayload) => api.post<{ data: Supplier }>('/suppliers', data),
  update: (id: number, data: Partial<SupplierPayload>) => api.put<{ data: Supplier }>(`/suppliers/${id}`, data),
  delete: (id: number) => api.delete(`/suppliers/${id}`),
}
