import api from '@/lib/axios'

export interface ShopBreakdown {
  location_id: number
  location_name: string
  total: string
}

export interface TopShop {
  rank: number
  location_id: number
  name: string
  total: string
}

export interface AdminDashboard {
  role: 'admin'
  sales: {
    today: string
    today_by_shop: ShopBreakdown[]
    this_month: string
    this_month_by_shop: ShopBreakdown[]
    top_shops_month: TopShop[]
  }
  expenses: {
    this_month: string
    this_month_by_shop: ShopBreakdown[]
  }
  profit: {
    today: string
    today_by_shop: ShopBreakdown[]
    this_month: string
    this_month_by_shop: ShopBreakdown[]
  }
  asset_value: {
    total: string
    by_shop: ShopBreakdown[]
  }
  store_asset_value: {
    total: string
    by_location: ShopBreakdown[]
  }
  saloon: {
    sales: {
      today: string
      today_by_shop: ShopBreakdown[]
      this_month: string
      this_month_by_shop: ShopBreakdown[]
    }
    profit: {
      today: string
      today_by_shop: ShopBreakdown[]
      this_month: string
      this_month_by_shop: ShopBreakdown[]
    }
    expenses: {
      this_month: string
      this_month_by_shop: ShopBreakdown[]
    }
    asset_value: {
      total: string
      by_shop: ShopBreakdown[]
    }
  }
  distributions: { pending: number }
  stock: { expiry_alerts: number; low_stock_alerts: number }
  users: { active: number }
  /** Stationery businesses only: sales split by line kind (before sale discounts). */
  stationery?: StationeryDashboard
  /** The shop shown; null = all shops (consolidated_dashboard). */
  location_id?: number | null
  /** Active shops for the picker. */
  shops?: { id: number; name: string }[]
}

export interface StoreKeeperDashboard {
  role: 'store_keeper'
  distributions: { pending: number; this_week: number }
  purchases: { this_month_count: number }
  stock: { expiry_alerts: number; low_stock_alerts: number }
}

export interface SellerDashboard {
  role: 'seller'
  sales_today: string
  sales_count_today: number
  reconciliation_pending: boolean
  low_stock_count: number
  attendance_today: 'clock_in' | 'clock_out' | null
  top_shops_month: TopShop[]
}

export type DashboardData = AdminDashboard | StoreKeeperDashboard | SellerDashboard

export const dashboardApi = {
  /** Admins: a shop id, 'all' (needs consolidated_dashboard), or nothing for the server's default. */
  get: (locationId?: number | 'all') =>
    api.get<{ data: DashboardData }>('/dashboard', locationId === undefined ? undefined : { params: { location_id: locationId } }),
}

export interface StationeryActivityRow {
  activity: string
  label: string
  lines: number
  revenue: string
  profit: string
}

export interface StationeryDashboard {
  /** P2-4 (orders.manage, Customers module): orders being worked on, due or late, and customer debt. */
  orders?: { open: number; due: number; debt: string }
  /** P2-3 (wastage.approve only): entries waiting for approval, and this month's approved cost. */
  wastage?: { pending: number; this_month_cost: string }
  /** P2-2 (counters.review only): today's unaccounted pages (unreviewed) and readings waiting for review. */
  counters?: { today_unaccounted_pages: number; today_value: string; needs_review: number }
  /** Phase 2 equipment register: book value of assets in use, and maintenance due within 7 days or past. */
  equipment?: {
    asset_value: string
    maintenance_due: Array<{ asset_id: number; code: string; name: string; next_due_on: string; overdue: boolean }>
  }
  today: { products: string; services: string }
  this_month: { products: string; services: string }
  services_by_activity_month: StationeryActivityRow[]
}
