import { createBrowserRouter, Navigate, type RouteObject } from 'react-router-dom'
import ProtectedRoute from '@/components/ProtectedRoute'
import RoleRoute from '@/components/RoleRoute'
import EntitlementRoute from '@/components/EntitlementRoute'
import PermissionRoute from '@/components/PermissionRoute'
import BusinessTypeRoute from '@/components/BusinessTypeRoute'
import { RETAIL_FAMILY } from '@/lib/businessType'
import HomeRoute from '@/components/HomeRoute'
import RolesPage from '@/pages/RolesPage'
import BrandedLoginPage from '@/pages/auth/BrandedLoginPage'
import AppLayout from '@/components/layout/AppLayout'
import PlatformLayout from '@/components/layout/PlatformLayout'
import BusinessesPage from '@/pages/platform/BusinessesPage'
import NewBusinessPage from '@/pages/platform/NewBusinessPage'
import BusinessDetailPage from '@/pages/platform/BusinessDetailPage'
import PlansPage from '@/pages/platform/PlansPage'
import RevenuePage from '@/pages/platform/RevenuePage'
import TwoFactorPage from '@/pages/account/TwoFactorPage'
import LoginPage from '@/pages/auth/LoginPage'
import ProductsPage from '@/pages/ProductsPage'
import StockPage from '@/pages/StockPage'
import StockMovementHistoryPage from '@/pages/stock/StockMovementHistoryPage'
import DistributionsPage from '@/pages/DistributionsPage'
import SalesReportPage from '@/pages/SalesReportPage'
import BankTransactionsPage from '@/pages/BankTransactionsPage'
import CreateDistributionPage from '@/pages/distributions/CreateDistributionPage'
import ConfirmDistributionPage from '@/pages/distributions/ConfirmDistributionPage'
import SalesPage from '@/pages/SalesPage'
import NewSalePage from '@/pages/sales/NewSalePage'
import PurchasesPage from '@/pages/PurchasesPage'
import NewPurchasePage from '@/pages/purchases/NewPurchasePage'
import UsersPage from '@/pages/UsersPage'
import ProductFormPage from '@/pages/products/ProductFormPage'
import AttendancePage from '@/pages/AttendancePage'
import ExpensesPage from '@/pages/ExpensesPage'
import PnlPage from '@/pages/PnlPage'
import NewsPage from '@/pages/NewsPage'
import ClientsPage from '@/pages/ClientsPage'
import SendSmsPage from '@/pages/SendSmsPage'
import CategoriesPage from '@/pages/CategoriesPage'
import SuppliersPage from '@/pages/SuppliersPage'
import ServicesPage from '@/pages/ServicesPage'
import MaterialUsePage from '@/pages/MaterialUsePage'
import EquipmentPage from '@/pages/EquipmentPage'
import CountersPage from '@/pages/CountersPage'
import WastagePage from '@/pages/WastagePage'
import OrdersPage from '@/pages/OrdersPage'
import PerformancePage from '@/pages/PerformancePage'
import GraphicalViewPage from '@/pages/GraphicalViewPage'
import SlowProductsPage from '@/pages/ai-reports/SlowProductsPage'
import TopClientsPage from '@/pages/ai-reports/TopClientsPage'
import FastestProductsPage from '@/pages/ai-reports/FastestProductsPage'
import ProductSaleRatePage from '@/pages/ProductSaleRatePage'
import SaloonCenterPage from '@/pages/SaloonCenterPage'
import ProvidersPage from '@/pages/ProvidersPage'
import SaloonServicesPage from '@/pages/SaloonServicesPage'
import SaloonToolsPage from '@/pages/SaloonToolsPage'
import SubscriptionPage from '@/pages/SubscriptionPage'
import BusinessSettingsPage from '@/pages/BusinessSettingsPage'
import DriversPage from '@/pages/drivers/DriversPage'
import DriverFormPage from '@/pages/drivers/DriverFormPage'
import DriverDetailPage from '@/pages/drivers/DriverDetailPage'
import AssignmentsPage from '@/pages/assignments/AssignmentsPage'
import RentPage from '@/pages/rent/RentPage'
import AgreementDetailPage from '@/pages/rent/AgreementDetailPage'
import ReconciliationPage from '@/pages/rent/ReconciliationPage'
import FleetExpensesPage from '@/pages/fleetops/ExpensesPage'
import IncidentsPage from '@/pages/fleetops/IncidentsPage'
import RemindersPage from '@/pages/fleetops/RemindersPage'
import VehicleReportsPage from '@/pages/fleetops/VehicleReportsPage'
import { PortalHome, PortalLayout, PortalLogin, PortalPayments, PortalRequests, PortalSchedule } from '@/portal/PortalPages'
import FleetPage from '@/pages/fleet/FleetPage'
import VehicleFormPage from '@/pages/fleet/VehicleFormPage'
import VehicleDetailPage from '@/pages/fleet/VehicleDetailPage'

export const appRoutes: RouteObject[] = [
  {
    path: '/biashara-kidigit',
    element: <LoginPage />,
  },
  {
    path: '/biashara-kidigit/:slug',
    element: <BrandedLoginPage />,
  },
  {
    path: '/login',
    element: <Navigate to="/biashara-kidigit" replace />,
  },
  // Vehicle V7: the driver portal, with its own session (never the staff login).
  {
    path: '/driver/:slug',
    children: [
      { index: true, element: <PortalLogin /> },
      {
        element: <PortalLayout />,
        children: [
          { path: 'home', element: <PortalHome /> },
          { path: 'schedule', element: <PortalSchedule /> },
          { path: 'payments', element: <PortalPayments /> },
          { path: 'requests', element: <PortalRequests /> },
        ],
      },
    ],
  },
  {
    element: <ProtectedRoute />,
    children: [
      {
        element: <RoleRoute allow={['super_admin']} />,
        children: [
          {
            path: '/platform',
            element: <PlatformLayout />,
            children: [
              { index: true, element: <Navigate to="/platform/businesses" replace /> },
              { path: 'businesses', element: <BusinessesPage /> },
              { path: 'businesses/new', element: <NewBusinessPage /> },
              { path: 'businesses/:id', element: <BusinessDetailPage /> },
              { path: 'plans', element: <PlansPage /> },
              { path: 'revenue', element: <RevenuePage /> },
              { path: 'account/security', element: <TwoFactorPage /> },
            ],
          },
        ],
      },
      {
        element: <RoleRoute allow={['admin', 'store_keeper', 'seller']} redirectTo="/platform/businesses" />,
        children: [
      {
        path: '/',
        element: <AppLayout />,
        children: [
          // The home screen depends on the business type
          { index: true, element: <HomeRoute /> },
          // Screens both business types share: the server does not check the type on these.
          { element: <PermissionRoute perm="settings.manage" />, children: [
            { path: 'subscription', element: <SubscriptionPage /> },
            { path: 'settings', element: <BusinessSettingsPage /> },
          ] },
          // Own two-step login (admins; the page says so to anyone else, and the API refuses set-up).
          { path: 'account/security', element: <TwoFactorPage /> },
          { element: <PermissionRoute perm="users.manage" />, children: [{ path: 'users', element: <UsersPage /> }] },
          { element: <PermissionRoute perm="roles.manage" />, children: [{ path: 'roles', element: <RolesPage /> }] },
          // Vehicle business: Fleet, Drivers, Assignments, Rent
          {
            element: <BusinessTypeRoute type="vehicle" />,
            children: [
              {
                element: <PermissionRoute perm="fleet.view" />,
                children: [
                  { path: 'fleet', element: <FleetPage /> },
                  { element: <PermissionRoute perm="fleet.manage" />, children: [{ path: 'fleet/new', element: <VehicleFormPage /> }] },
                  { path: 'fleet/:id', element: <VehicleDetailPage /> },
                  { element: <PermissionRoute perm="fleet.manage" />, children: [{ path: 'fleet/:id/edit', element: <VehicleFormPage /> }] },
                  { path: 'drivers', element: <DriversPage /> },
                  { element: <PermissionRoute perm="drivers.manage" />, children: [{ path: 'drivers/new', element: <DriverFormPage /> }] },
                  { path: 'drivers/:id', element: <DriverDetailPage /> },
                  { element: <PermissionRoute perm="drivers.manage" />, children: [{ path: 'drivers/:id/edit', element: <DriverFormPage /> }] },
                  { path: 'assignments', element: <AssignmentsPage /> },
                  { path: 'vehicle-expenses', element: <FleetExpensesPage /> },
                  { path: 'incidents', element: <IncidentsPage /> },
                  { path: 'reminders', element: <RemindersPage /> },
                ],
              },
              // V6: reports open with fleet.view or rent.view (the page lists only the reports allowed).
              { path: 'vehicle-reports', element: <VehicleReportsPage /> },
              {
                element: <PermissionRoute perm="rent.view" />,
                children: [
                  { path: 'rent', element: <RentPage /> },
                  { path: 'rent/reconciliation', element: <ReconciliationPage /> },
                  { path: 'rent/:id', element: <AgreementDetailPage /> },
                ],
              },
            ],
          },
          // Retail business: everything else
          {
            // The retail engine: retail and stationery businesses.
            element: <BusinessTypeRoute types={RETAIL_FAMILY} />,
            children: [
          { path: 'products', element: <ProductsPage /> },
          { path: 'stock', element: <StockPage /> },
          { path: 'stock/history/:productId/:locationId', element: <StockMovementHistoryPage /> },
          { path: 'sales', element: <SalesPage /> },
          // Reconciliation is hidden (owner, 2026-12-14); data and API are kept so it can return.
          { path: 'reconciliations', element: <Navigate to="/" replace /> },
          { path: 'expenses', element: <ExpensesPage /> },
          // Plan features and business modules: a locked or disabled screen renders the upgrade page
          {
            element: <EntitlementRoute modules={['customers']} />,
            children: [
              { path: 'clients', element: <ClientsPage /> },
              { element: <PermissionRoute perm="sms.send" />, children: [{ path: 'sms', element: <SendSmsPage /> }] },
            ],
          },
          {
            element: <EntitlementRoute modules={['distribution']} />,
            children: [
              { path: 'distributions', element: <DistributionsPage /> },
              { path: 'distributions/:id/confirm', element: <ConfirmDistributionPage /> },
              {
                element: <PermissionRoute perm="distributions.create" />,
                children: [{ path: 'distributions/new', element: <CreateDistributionPage /> }],
              },
            ],
          },
          {
            element: <EntitlementRoute modules={['saloon_center']} />,
            children: [
              { path: 'saloon-center', element: <SaloonCenterPage /> },
              {
                element: <PermissionRoute perm="saloon.manage" />,
                children: [
                  { path: 'saloon-services', element: <SaloonServicesPage /> },
                  { path: 'saloon-tools', element: <SaloonToolsPage /> },
                ],
              },
            ],
          },
          {
            element: <EntitlementRoute modules={['attendance']} feature="attendance" />,
            children: [{ path: 'attendance', element: <AttendancePage /> }],
          },
          { path: 'news', element: <NewsPage /> },
          // Screens behind a permission (Project 4): the key mirrors the backend check.
          { element: <PermissionRoute perm="categories.manage" />, children: [{ path: 'categories', element: <CategoriesPage /> }] },
          { element: <PermissionRoute perm="suppliers.manage" />, children: [{ path: 'suppliers', element: <SuppliersPage /> }] },
          // Stationery only: services, their prices and material recipes.
          { element: <BusinessTypeRoute type="stationery" />, children: [
            { element: <PermissionRoute perm="services.manage" />, children: [{ path: 'services', element: <ServicesPage /> }] },
            { element: <PermissionRoute perm="reports.sales" />, children: [
              { path: 'reports/material-use', element: <MaterialUsePage /> },
              { path: 'reports/performance', element: <PerformancePage /> },
            ] },
            { element: <PermissionRoute perm="equipment.manage" />, children: [{ path: 'equipment', element: <EquipmentPage /> }] },
            { element: <PermissionRoute perm="counters.record" />, children: [{ path: 'counters', element: <CountersPage /> }] },
            { element: <PermissionRoute perm="wastage.record" />, children: [{ path: 'wastage', element: <WastagePage /> }] },
            { element: <EntitlementRoute modules={['customers']} />, children: [
              { element: <PermissionRoute perm="orders.manage" />, children: [{ path: 'orders', element: <OrdersPage /> }] },
            ] },
          ] },
          { element: <PermissionRoute perm="providers.manage" />, children: [{ path: 'providers', element: <ProvidersPage /> }] },
          { element: <PermissionRoute perm="reports.sales" />, children: [{ path: 'reports/sales', element: <SalesReportPage /> }] },
          { element: <EntitlementRoute feature="bank_cash" />, children: [
            { element: <PermissionRoute perm="bank.manage" />, children: [{ path: 'bank', element: <BankTransactionsPage /> }] },
          ] },
          { element: <PermissionRoute perm="products.manage" />, children: [
            { path: 'products/new', element: <ProductFormPage /> },
            { path: 'products/:id/edit', element: <ProductFormPage /> },
          ] },
          // Whole-business insight screens: admin base (data scope) plus reports.insights.
          {
            element: <PermissionRoute perm="reports.insights" allow={['admin']} />,
            children: [
              {
                element: <EntitlementRoute feature="branch_comparison" />,
                children: [{ path: 'graphical-view', element: <GraphicalViewPage /> }],
              },
              { path: 'reports/product-sale-rate', element: <ProductSaleRatePage /> },
              {
                element: <EntitlementRoute feature="ai_reports" />,
                children: [
                  { path: 'ai-reports/slow-products',    element: <SlowProductsPage /> },
                  { path: 'ai-reports/fastest-products', element: <FastestProductsPage /> },
                ],
              },
              {
                element: <EntitlementRoute modules={['customers']} feature="ai_reports" />,
                children: [{ path: 'ai-reports/top-clients', element: <TopClientsPage /> }],
              },
            ],
          },
          // Admin + store_keeper bases (the P&L screen is built for the store/business view)
          { element: <PermissionRoute perm="purchases.view" />, children: [{ path: 'purchases', element: <PurchasesPage /> }] },
          {
            element: <PermissionRoute perm="reports.pnl" allow={['admin', 'store_keeper']} />,
            children: [{ path: 'reports/pnl', element: <PnlPage /> }],
          },
          // A seller may receive into their own shop when direct_purchase_roles allows it (checked in the page)
          {
            element: <RoleRoute allow={['admin', 'store_keeper', 'seller']} />,
            children: [
              { path: 'purchases/new', element: <NewPurchasePage /> },
            ],
          },
          {
            element: <PermissionRoute perm="sales.record" />,
            children: [
              { path: 'sales/new', element: <NewSalePage /> },
            ],
          },
            ],
          },
        ],
      },
        ],
      },
    ],
  },
]

export const router = createBrowserRouter(appRoutes)
