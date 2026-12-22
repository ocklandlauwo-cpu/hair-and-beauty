import api from '@/lib/axios'

/** A client's agreed prices (stationery P2-5): on services, or on products per single unit. */
export interface ClientPrice {
  id: number
  kind: 'product' | 'service'
  product_id: number | null
  service_id: number | null
  name: string
  unit: string | null
  standard_price: string | null
  price: string
}

export const clientPricesApi = {
  list: (clientId: number) => api.get<{ data: ClientPrice[] }>(`/clients/${clientId}/prices`),
  set: (clientId: number, data: { product_id?: number; service_id?: number; price: number }) =>
    api.post<{ data: ClientPrice }>(`/clients/${clientId}/prices`, data),
  remove: (clientId: number, priceId: number) => api.delete(`/clients/${clientId}/prices/${priceId}`),
}
