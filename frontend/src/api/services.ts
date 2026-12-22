import api from '@/lib/axios'

/** Stationery services (printing, binding...) and their material recipes. */

export type ServiceActivity =
  | 'printing' | 'photocopy' | 'scanning' | 'binding' | 'lamination' | 'passport'
  | 'typing' | 'internet' | 'online_applications' | 'design' | 'stamps' | 'other'

export type ChargeUnit = 'page' | 'document' | 'piece' | 'set' | 'minute' | 'hour' | 'application'

export const ACTIVITY_LABELS: Record<ServiceActivity, string> = {
  printing: 'Printing', photocopy: 'Photocopy', scanning: 'Scanning', binding: 'Binding',
  lamination: 'Lamination', passport: 'Passport photos', typing: 'Typing', internet: 'Internet',
  online_applications: 'Online applications', design: 'Design', stamps: 'Stamps', other: 'Other',
}

export const CHARGE_UNITS: ChargeUnit[] = ['page', 'document', 'piece', 'set', 'minute', 'hour', 'application']

export interface ServiceMaterial {
  product_id: number
  product_name: string
  unit: string | null
  quantity: string
  /** Paper used per sheet: a duplex line uses one sheet for two sides. */
  per_sheet: boolean
}

export interface Service {
  id: number
  name: string
  activity: ServiceActivity
  activity_label: string
  activity_on: boolean
  charge_unit: ChargeUnit
  price: string
  is_active: boolean
  /** True when the recipe has per-sheet paper, so a sale line can be duplex. */
  has_per_sheet: boolean
  materials: ServiceMaterial[]
  /** P2-2: the machine and counter this service's units click (null when none). */
  asset_id?: number | null
  counter?: MachineCounter | null
  clicks_per_unit?: number
  /** P2-5: bulk prices from a quantity up (the service's own price is 1+). */
  tiers?: Array<{ min_quantity: number; price: string }>
}

export type MachineCounter = 'bw' | 'colour'

export interface ServicePayload {
  name: string
  activity: ServiceActivity
  charge_unit: ChargeUnit
  price: number
  is_active?: boolean
  materials?: Array<{ product_id: number; quantity: number; per_sheet?: boolean }>
  asset_id?: number | null
  counter?: MachineCounter | null
  clicks_per_unit?: number
  tiers?: Array<{ min_quantity: number; price: number }>
}

export interface ServiceActivityRow {
  code: ServiceActivity
  label: string
  is_on: boolean
  services: number
}

export const servicesApi = {
  /** forSale: only active services of activities that are on. */
  list: (forSale = false) => api.get<{ data: Service[] }>('/services', { params: forSale ? { for_sale: 1 } : undefined }),
  create: (data: ServicePayload) => api.post<{ data: Service }>('/services', data),
  update: (id: number, data: Partial<ServicePayload>) => api.put<{ data: Service }>(`/services/${id}`, data),
  activities: () => api.get<{ data: ServiceActivityRow[] }>('/services/activities'),
  setActivitiesOff: (off: ServiceActivity[]) => api.put<{ data: ServiceActivityRow[] }>('/services/activities', { off }),
}

export interface MaterialUseRow {
  service_id: number
  service_name: string
  product_id: number
  product_name: string
  unit: string | null
  quantity: string
  cost: string
}

export interface MaterialUseReport {
  period: { from: string; to: string }
  rows: MaterialUseRow[]
  by_product: Array<{ product_id: number; product_name: string; unit: string | null; quantity: string; cost: string }>
  total_cost: string
}

export const materialUseApi = {
  get: (params: { from: string; to: string; location_id?: number }) =>
    api.get<{ data: MaterialUseReport }>('/reports/material-use', { params }),
}
