import api from '@/lib/axios'

export interface ShopBreakdown {
  location_id: number
  location_name: string
  total: string
}

export interface TopSeller {
  rank: number
  user_id: number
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
    top_sellers_month: TopSeller[]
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
  top_sellers_month: TopSeller[]
}

export type DashboardData = AdminDashboard | StoreKeeperDashboard | SellerDashboard

export const dashboardApi = {
  /** Admins: a shop id, 'all' (needs consolidated_dashboard), or nothing for the server's default. */
  get: (locationId?: number | 'all') =>
    api.get<{ data: DashboardData }>('/dashboard', locationId === undefined ? undefined : { params: { location_id: locationId } }),
}
