import api from '@/lib/axios'
import type { ApiResponse, PaginatedResponse } from '@/types'
import type { RentTermsInput } from '@/api/rent'

/** Rent sent with a new assignment (required from users with rent.manage). */
export interface AssignRentInput extends RentTermsInput {
  starts_on?: string
  deposit_amount?: number | null
  notes?: string | null
}

// ── Vehicles ─────────────────────────────────────────────────────────────
export type VehicleStatus = 'available' | 'assigned' | 'maintenance' | 'accident' | 'stolen' | 'disposed' | 'transferred'
export type DriverStatus = 'active' | 'inactive' | 'blacklisted'

export interface VehicleTypeRef { id: number; name: string }

export interface VehicleRow {
  id: number
  plate_number: string
  type: VehicleTypeRef | null
  make: string | null
  model: string | null
  status: VehicleStatus
  current_driver: { id: number; full_name: string } | null
}

export interface VehicleStatusChange {
  id: number
  from_status: VehicleStatus | null
  to_status: VehicleStatus
  reason: string | null
  changed_by: { id: number; name: string } | null
  created_at: string | null
}

export interface VehicleAssignmentRow {
  id: number
  driver: { id: number; full_name: string } | null
  starts_on: string | null
  ends_on: string | null
  end_reason: string | null
  /** FR-05 handover and return readings; absent from an older backend. */
  start_mileage?: number | null
  start_condition?: string | null
  end_mileage?: number | null
  end_condition?: string | null
}

export interface VehicleDetail extends VehicleRow {
  vehicle_type_id: number
  year: number | null
  colour: string | null
  chassis_number: string | null
  engine_number: string | null
  purchase_date: string | null
  purchase_cost: string | number | null
  notes: string | null
  created_at: string | null
  status_changes: VehicleStatusChange[]
  assignments: VehicleAssignmentRow[]
}

export interface VehicleInput {
  vehicle_type_id: number
  plate_number: string
  make?: string | null
  model?: string | null
  year?: number | null
  colour?: string | null
  chassis_number?: string | null
  engine_number?: string | null
  purchase_date?: string | null
  purchase_cost?: number | null
  notes?: string | null
}

export interface VehicleSummary {
  by_status: Record<VehicleStatus, number>
  without_driver: number
  limit: { max: number | null; used: number } | null
  /** Null when the user cannot see rent. */
  rent: { total_arrears: number; arrears_from_ended: number; drivers_behind: number } | null
  /** V5: items on the Due soon reminders list. */
  reminders_due?: number
}

export interface VehicleListParams {
  search?: string
  type_id?: number
  status?: VehicleStatus
  page?: number
}

export interface VehicleType {
  id: number
  name: string
  is_active: boolean
  vehicles_count: number
}

// ── Drivers ──────────────────────────────────────────────────────────────
export interface DriverRow {
  id: number
  full_name: string
  phone: string | null
  status: DriverStatus
  current_vehicle: { id: number; plate_number: string } | null
}

export interface Guarantor {
  id: number
  driver_id: number
  full_name: string
  phone: string | null
  national_id: string | null
  relationship: string | null
  address: string | null
  occupation: string | null
  notes: string | null
}

export interface GuarantorInput {
  full_name: string
  phone?: string | null
  national_id?: string | null
  relationship?: string | null
  address?: string | null
  occupation?: string | null
  notes?: string | null
}

export interface DriverAssignmentRow {
  id: number
  vehicle: { id: number; plate_number: string } | null
  starts_on: string | null
  ends_on: string | null
  end_reason: string | null
  /** FR-05 handover and return readings; absent from an older backend. */
  start_mileage?: number | null
  start_condition?: string | null
  end_mileage?: number | null
  end_condition?: string | null
}

export interface DriverDetail extends DriverRow {
  national_id: string | null
  licence_number: string | null
  licence_class: string | null
  licence_expiry: string | null
  date_of_birth: string | null
  address: string | null
  emergency_contact_name: string | null
  emergency_contact_phone: string | null
  notes: string | null
  created_at: string | null
  guarantors: Guarantor[]
  assignments: DriverAssignmentRow[]
  /** V7: the driver portal (PIN set and the driver active). */
  portal?: { enabled: boolean; pin_set_at: string | null; last_login_at: string | null; locked_until: string | null }
}

export interface DriverInput {
  full_name: string
  phone?: string | null
  national_id?: string | null
  licence_number?: string | null
  licence_class?: string | null
  licence_expiry?: string | null
  date_of_birth?: string | null
  address?: string | null
  emergency_contact_name?: string | null
  emergency_contact_phone?: string | null
  notes?: string | null
  status?: DriverStatus
}

export interface DriverListParams { search?: string; status?: DriverStatus; page?: number }

// ── Assignments ──────────────────────────────────────────────────────────
export interface AssignmentRow {
  id: number
  vehicle: { id: number; plate_number: string } | null
  driver: { id: number; full_name: string } | null
  starts_on: string | null
  ends_on: string | null
  end_reason: string | null
  /** FR-05 handover and return readings; absent from an older backend. */
  start_mileage?: number | null
  start_condition?: string | null
  end_mileage?: number | null
  end_condition?: string | null
}

export interface AssignmentListParams {
  /** 1 = current (not ended), 0 = ended. */
  open?: 0 | 1
  vehicle_id?: number
  driver_id?: number
  page?: number
}

// ── Documents ────────────────────────────────────────────────────────────
export type FleetDocumentOwner = 'vehicle' | 'driver' | 'guarantor' | 'agreement' | 'contract'

export interface FleetDocument {
  id: number
  kind: string
  original_name: string
  mime: string
  size_bytes: number
  created_at: string | null
}

export interface UploadDocumentInput {
  owner_type: FleetDocumentOwner
  owner_id: number
  kind: string
  file: File
}

/** The API path of a document's file. It needs the auth header, so fetch it as a blob; never use it as a bare link. */
export function documentFileUrl(id: number): string {
  return `/fleet-documents/${id}/file`
}

export const fleetApi = {
  // vehicle types
  listVehicleTypes: () => api.get<ApiResponse<VehicleType[]>>('/vehicle-types'),
  createVehicleType: (data: { name: string }) => api.post<ApiResponse<VehicleType>>('/vehicle-types', data),
  updateVehicleType: (id: number, data: { name?: string; is_active?: boolean }) =>
    api.put<ApiResponse<VehicleType>>(`/vehicle-types/${id}`, data),
  deleteVehicleType: (id: number) => api.delete<void>(`/vehicle-types/${id}`),

  // vehicles
  listVehicles: (params: VehicleListParams = {}) => api.get<PaginatedResponse<VehicleRow>>('/vehicles', { params }),
  vehicleSummary: () => api.get<ApiResponse<VehicleSummary>>('/vehicles/summary'),
  getVehicle: (id: number) => api.get<ApiResponse<VehicleDetail>>(`/vehicles/${id}`),
  createVehicle: (data: VehicleInput) => api.post<ApiResponse<VehicleDetail>>('/vehicles', data),
  updateVehicle: (id: number, data: VehicleInput) => api.put<ApiResponse<VehicleDetail>>(`/vehicles/${id}`, data),
  deleteVehicle: (id: number) => api.delete<void>(`/vehicles/${id}`),
  setPortalPin: (driverId: number) =>
    api.post<ApiResponse<{ pin: string; portal_path: string; portal: NonNullable<DriverDetail['portal']> }>>(`/drivers/${driverId}/portal-pin`),
  disablePortal: (driverId: number) => api.delete<ApiResponse<{ portal: NonNullable<DriverDetail['portal']> }>>(`/drivers/${driverId}/portal-pin`),
  changeVehicleStatus: (id: number, data: { status: VehicleStatus; reason?: string | null }) =>
    api.post<ApiResponse<{ id: number; status: VehicleStatus }>>(`/vehicles/${id}/status`, data),

  // drivers and guarantors
  listDrivers: (params: DriverListParams = {}) => api.get<PaginatedResponse<DriverRow>>('/drivers', { params }),
  getDriver: (id: number) => api.get<ApiResponse<DriverDetail>>(`/drivers/${id}`),
  createDriver: (data: DriverInput) => api.post<ApiResponse<DriverDetail>>('/drivers', data),
  updateDriver: (id: number, data: Partial<DriverInput>) => api.put<ApiResponse<DriverDetail>>(`/drivers/${id}`, data),
  deleteDriver: (id: number) => api.delete<void>(`/drivers/${id}`),
  createGuarantor: (driverId: number, data: GuarantorInput) =>
    api.post<ApiResponse<Guarantor>>(`/drivers/${driverId}/guarantors`, data),
  updateGuarantor: (id: number, data: Partial<GuarantorInput>) => api.put<ApiResponse<Guarantor>>(`/guarantors/${id}`, data),
  deleteGuarantor: (id: number) => api.delete<void>(`/guarantors/${id}`),

  // assignments
  listAssignments: (params: AssignmentListParams = {}) => api.get<PaginatedResponse<AssignmentRow>>('/assignments', { params }),
  assign: (data: { vehicle_id: number; driver_id: number; starts_on: string; start_mileage?: number | null; start_condition?: string | null; rent?: AssignRentInput }) =>
    api.post<ApiResponse<AssignmentRow>>('/assignments', data),
  endAssignment: (id: number, data: { ends_on: string; reason: string; end_mileage?: number | null; end_condition?: string | null }) =>
    api.post<ApiResponse<AssignmentRow>>(`/assignments/${id}/end`, data),

  // documents
  listDocuments: (ownerType: FleetDocumentOwner, ownerId: number) =>
    api.get<ApiResponse<FleetDocument[]>>('/fleet-documents', { params: { owner_type: ownerType, owner_id: ownerId } }),
  uploadDocument: ({ owner_type, owner_id, kind, file }: UploadDocumentInput) => {
    const form = new FormData()
    form.append('owner_type', owner_type)
    form.append('owner_id', String(owner_id))
    form.append('kind', kind)
    form.append('file', file)
    // multipart: the instance default (JSON) would serialise the FormData.
    return api.post<ApiResponse<FleetDocument>>('/fleet-documents', form, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  /** The file itself, fetched with the auth header (a document is never a public link). */
  fetchDocumentFile: (id: number) => api.get<Blob>(documentFileUrl(id), { responseType: 'blob' }),
  deleteDocument: (id: number) => api.delete<void>(`/fleet-documents/${id}`),
}
