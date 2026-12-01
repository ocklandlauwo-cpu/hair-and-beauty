import { createBrowserRouter, Navigate } from 'react-router-dom'
import ProtectedRoute from '@/components/ProtectedRoute'
import RoleRoute from '@/components/RoleRoute'
import EntitlementRoute from '@/components/EntitlementRoute'
import AppLayout from '@/components/layout/AppLayout'
import PlatformLayout from '@/components/layout/PlatformLayout'
import BusinessesPage from '@/pages/platform/BusinessesPage'
import NewBusinessPage from '@/pages/platform/NewBusinessPage'
import BusinessDetailPage from '@/pages/platform/BusinessDetailPage'
import PlansPage from '@/pages/platform/PlansPage'
import RevenuePage from '@/pages/platform/RevenuePage'
import LoginPage from '@/pages/auth/LoginPage'
import DashboardPage from '@/pages/DashboardPage'
import ProductsPage from '@/pages/ProductsPage'
import StockPage from '@/pages/StockPage'
import StockMovementHistoryPage from '@/pages/stock/StockMovementHistoryPage'
import DistributionsPage from '@/pages/DistributionsPage'
import SalesReportPage from '@/pages/SalesReportPage'
import CreateDistributionPage from '@/pages/distributions/CreateDistributionPage'
import ConfirmDistributionPage from '@/pages/distributions/ConfirmDistributionPage'
import SalesPage from '@/pages/SalesPage'
import NewSalePage from '@/pages/sales/NewSalePage'
import PurchasesPage from '@/pages/PurchasesPage'
import NewPurchasePage from '@/pages/purchases/NewPurchasePage'
import UsersPage from '@/pages/UsersPage'
import ProductFormPage from '@/pages/products/ProductFormPage'
import ReconciliationPage from '@/pages/ReconciliationPage'
import AttendancePage from '@/pages/AttendancePage'
import ExpensesPage from '@/pages/ExpensesPage'
import PnlPage from '@/pages/PnlPage'
import NewsPage from '@/pages/NewsPage'
import ClientsPage from '@/pages/ClientsPage'
import CategoriesPage from '@/pages/CategoriesPage'
import GraphicalViewPage from '@/pages/GraphicalViewPage'
import SlowProductsPage from '@/pages/ai-reports/SlowProductsPage'
import TopClientsPage from '@/pages/ai-reports/TopClientsPage'
import FastestProductsPage from '@/pages/ai-reports/FastestProductsPage'
import SaloonCenterPage from '@/pages/SaloonCenterPage'
import ProvidersPage from '@/pages/ProvidersPage'
import SaloonServicesPage from '@/pages/SaloonServicesPage'
import SaloonToolsPage from '@/pages/SaloonToolsPage'
import SubscriptionPage from '@/pages/SubscriptionPage'
import BusinessSettingsPage from '@/pages/BusinessSettingsPage'

export const router = createBrowserRouter([
  {
    path: '/biashara-kidigit',
    element: <LoginPage />,
  },
  {
    path: '/login',
    element: <Navigate to="/biashara-kidigit" replace />,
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
          // All authenticated roles
          { index: true, element: <DashboardPage /> },
          { path: 'products', element: <ProductsPage /> },
          { path: 'stock', element: <StockPage /> },
          { path: 'stock/history/:productId/:locationId', element: <StockMovementHistoryPage /> },
          { path: 'sales', element: <SalesPage /> },
          { path: 'reconciliations', element: <ReconciliationPage /> },
          { path: 'expenses', element: <ExpensesPage /> },
          // Plan features and business modules: a locked or disabled screen renders the upgrade page
          {
            element: <EntitlementRoute modules={['customers']} />,
            children: [{ path: 'clients', element: <ClientsPage /> }],
          },
          {
            element: <EntitlementRoute modules={['distribution']} />,
            children: [
              { path: 'distributions', element: <DistributionsPage /> },
              { path: 'distributions/:id/confirm', element: <ConfirmDistributionPage /> },
              {
                element: <RoleRoute allow={['admin', 'store_keeper']} />,
                children: [{ path: 'distributions/new', element: <CreateDistributionPage /> }],
              },
            ],
          },
          {
            element: <EntitlementRoute modules={['saloon_center']} />,
            children: [
              { path: 'saloon-center', element: <SaloonCenterPage /> },
              {
                element: <RoleRoute allow={['admin']} />,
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
          // Admin only
          {
            element: <RoleRoute allow={['admin']} />,
            children: [
              { path: 'subscription', element: <SubscriptionPage /> },
              { path: 'settings', element: <BusinessSettingsPage /> },
              { path: 'users', element: <UsersPage /> },
              { path: 'categories', element: <CategoriesPage /> },
              { path: 'providers', element: <ProvidersPage /> },
              { path: 'reports/sales', element: <SalesReportPage /> },
              { path: 'products/new', element: <ProductFormPage /> },
              { path: 'products/:id/edit', element: <ProductFormPage /> },
              {
                element: <EntitlementRoute feature="branch_comparison" />,
                children: [{ path: 'graphical-view', element: <GraphicalViewPage /> }],
              },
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
          // Admin + store_keeper
          {
            element: <RoleRoute allow={['admin', 'store_keeper']} />,
            children: [
              { path: 'purchases', element: <PurchasesPage /> },
              { path: 'reports/pnl', element: <PnlPage /> },
            ],
          },
          // A seller may receive into their own shop when direct_purchase_roles allows it (checked in the page)
          {
            element: <RoleRoute allow={['admin', 'store_keeper', 'seller']} />,
            children: [
              { path: 'purchases/new', element: <NewPurchasePage /> },
            ],
          },
          // Admin + seller
          {
            element: <RoleRoute allow={['admin', 'seller']} />,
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
])
