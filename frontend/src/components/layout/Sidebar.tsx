import { useState } from 'react'
import { NavLink, useLocation } from 'react-router-dom'
import {
  LayoutDashboard, Package, Boxes, Truck, ShoppingCart, CreditCard, FileText,
  Users, TrendingUp, Clock, Receipt, UserRound, Tag, BarChart2,
  BrainCircuit, TrendingDown, ChevronDown, Trophy, Zap, Settings, RefreshCw,
  FileBarChart, MessageSquare, Scissors, Landmark, Percent, BadgeCheck, Lock, SlidersHorizontal, ShieldCheck,
  Car, IdCard, Link2, Wallet, TriangleAlert, BellRing, Printer, Layers, Wrench, Gauge, Recycle, Factory, ClipboardList, UserCheck,
  type LucideIcon,
} from 'lucide-react'
import { useAuth } from '@/contexts/AuthContext'
import { useEntitlements, type EntitlementsAccess } from '@/hooks/useEntitlements'
import { usePermissions } from '@/hooks/usePermissions'
import { useBusinessBrand } from '@/hooks/useBusinessBrand'
import type { PermissionKey } from '@/lib/permissions'
import { cn } from '@/lib/utils'
import type { BusinessModule, PlanFeature, Role } from '@/types'

/** Plan / module tags: a module that is off hides the item; a locked feature shows it with a lock. */
interface Gated {
  feature?: PlanFeature
  modules?: BusinessModule[]
  /** The permission the screen's action needs (mirrors the backend check). */
  perm?: PermissionKey
  /** Shown when the user holds at least one of these (e.g. the vehicle dashboard). */
  anyPerm?: PermissionKey[]
  /** Extra visibility rule (e.g. Purchases depends on direct_purchase_roles). */
  visible?: (access: EntitlementsAccess, role: Role) => boolean
}

interface FlatLink extends Gated {
  kind: 'link'
  to: string
  label: string
  icon: LucideIcon
}

interface NestedGroup {
  kind: 'group'
  label: string
  icon: LucideIcon
  children: NavChild[]
}

type NavChild = FlatLink | NestedGroup

type TopLevelEntry =
  | (FlatLink & { roles: readonly Role[] })
  | (NestedGroup & { roles: readonly Role[] })

const allEntries: TopLevelEntry[] = [
  { kind: 'link', to: '/',                label: 'Dashboard',      icon: LayoutDashboard, roles: ['admin', 'store_keeper', 'seller'] },
  { kind: 'link', to: '/stock',           label: 'Stock',          icon: Boxes,           roles: ['admin', 'store_keeper', 'seller'] },
  { kind: 'link', to: '/saloon-center',   label: 'Saloon Center',  icon: Scissors,        roles: ['admin', 'store_keeper', 'seller'], modules: ['saloon_center'] },
  { kind: 'link', to: '/expenses',        label: 'Expenses',       icon: Receipt,         roles: ['admin'] },
  { kind: 'link', to: '/counters',        label: 'Machine Counters', icon: Gauge,         roles: ['admin', 'seller'], perm: 'counters.record', visible: (access) => access.businessType === 'stationery' },
  { kind: 'link', to: '/orders',          label: 'Customer Orders',  icon: ClipboardList, roles: ['admin', 'seller'], modules: ['customers'], perm: 'orders.manage', visible: (access) => access.businessType === 'stationery' },
  { kind: 'link', to: '/wastage',         label: 'Wastage',          icon: Recycle,       roles: ['admin', 'store_keeper', 'seller'], perm: 'wastage.record', visible: (access) => access.businessType === 'stationery' },
  { kind: 'link', to: '/equipment',       label: 'Equipment',      icon: Wrench,          roles: ['admin'], perm: 'equipment.manage', visible: (access) => access.businessType === 'stationery' },
  { kind: 'link', to: '/subscription',    label: 'Subscription',   icon: BadgeCheck,      roles: ['admin'], perm: 'settings.manage' },
  { kind: 'link', to: '/bank',            label: 'Bank Transactions', icon: Landmark,     roles: ['admin'], perm: 'bank.manage', feature: 'bank_cash' },

  // Non-admin flat access to routes that move into admin-only groups below —
  // store_keeper/seller sidebars are unaffected by the admin restructure.
  { kind: 'link', to: '/products',       label: 'Products',       icon: Package,      roles: ['store_keeper', 'seller'] },
  { kind: 'link', to: '/purchases',      label: 'Purchases',      icon: CreditCard,   roles: ['store_keeper'], visible: canPurchase, perm: 'purchases.view' },
  // A seller has no purchases list: the link opens the form (their own shop only).
  { kind: 'link', to: '/purchases/new',  label: 'Purchases',      icon: CreditCard,   roles: ['seller'], visible: canPurchase },
  { kind: 'link', to: '/distributions',  label: 'Distributions',  icon: Truck,        roles: ['store_keeper', 'seller'], modules: ['distribution'] },
  { kind: 'link', to: '/clients',        label: 'Clients',        icon: UserRound,    roles: ['store_keeper', 'seller'], modules: ['customers'] },
  { kind: 'link', to: '/sales',          label: 'Sales',          icon: ShoppingCart, roles: ['store_keeper', 'seller'] },
  { kind: 'link', to: '/attendance',     label: 'Attendance',     icon: Clock,        roles: ['store_keeper', 'seller'], modules: ['attendance'], feature: 'attendance' },
  { kind: 'link', to: '/reports/pnl',    label: 'P&L Report',     icon: TrendingUp,   roles: ['store_keeper'], perm: 'reports.pnl' },

  // Admin-only grouped menus
  {
    kind: 'group',
    label: 'Product Cycle',
    icon: RefreshCw,
    roles: ['admin'],
    children: [
      { kind: 'link', to: '/purchases',     label: 'Purchases',     icon: CreditCard, perm: 'purchases.view' },
      { kind: 'link', to: '/distributions', label: 'Distributions', icon: Truck, modules: ['distribution'] },
      { kind: 'link', to: '/sales',         label: 'Sales',         icon: ShoppingCart },
    ],
  },
  {
    kind: 'group',
    label: 'Settings',
    icon: Settings,
    roles: ['admin'],
    children: [
      { kind: 'link', to: '/settings',   label: 'Business Settings', icon: SlidersHorizontal, perm: 'settings.manage' },
      { kind: 'link', to: '/users',      label: 'Users',      icon: Users, perm: 'users.manage' },
      { kind: 'link', to: '/roles',      label: 'Roles',      icon: ShieldCheck, perm: 'roles.manage' },
      { kind: 'link', to: '/products',   label: 'Products',   icon: Package },
      { kind: 'link', to: '/categories', label: 'Categories', icon: Tag, perm: 'categories.manage' },
      { kind: 'link', to: '/suppliers',  label: 'Suppliers',  icon: Factory, perm: 'suppliers.manage' },
      { kind: 'link', to: '/services',   label: 'Services',   icon: Printer, perm: 'services.manage', visible: (access) => access.businessType === 'stationery' },
      { kind: 'link', to: '/clients',          label: 'Clients',          icon: UserRound, modules: ['customers'] },
      { kind: 'link', to: '/sms',              label: 'Send SMS',         icon: MessageSquare, modules: ['customers'], perm: 'sms.send' },
      { kind: 'link', to: '/providers',        label: 'Providers',        icon: UserRound, perm: 'providers.manage' },
      { kind: 'link', to: '/saloon-services',  label: 'Saloon Services',  icon: Scissors, modules: ['saloon_center'], perm: 'saloon.manage' },
      { kind: 'link', to: '/saloon-tools',     label: 'Saloon Tools',     icon: Boxes, modules: ['saloon_center'], perm: 'saloon.manage' },
      { kind: 'link', to: '/news',       label: 'News',       icon: FileText },
      { kind: 'link', to: '/attendance', label: 'Attendance', icon: Clock, modules: ['attendance'], feature: 'attendance' },
    ],
  },
  {
    kind: 'group',
    label: 'Report',
    icon: FileBarChart,
    roles: ['admin'],
    children: [
      { kind: 'link', to: '/graphical-view', label: 'Graphical View', icon: BarChart2, feature: 'branch_comparison', perm: 'reports.insights' },
      { kind: 'link', to: '/reports/pnl',    label: 'P&L Report',     icon: TrendingUp, perm: 'reports.pnl' },
      { kind: 'link', to: '/reports/sales',  label: 'Sales Report',   icon: Landmark, perm: 'reports.sales' },
      { kind: 'link', to: '/reports/performance', label: 'Employee Performance', icon: UserCheck, perm: 'reports.sales', visible: (access) => access.businessType === 'stationery' },
      { kind: 'link', to: '/reports/material-use', label: 'Material Use', icon: Layers, perm: 'reports.sales', visible: (access) => access.businessType === 'stationery' },
      { kind: 'link', to: '/reports/product-sale-rate', label: 'Product Sale Rate', icon: Percent, perm: 'reports.insights' },
      {
        kind: 'group',
        label: 'AI - Report',
        icon: BrainCircuit,
        children: [
          { kind: 'link', to: '/ai-reports/slow-products',    label: 'Slow Products',    icon: TrendingDown, feature: 'ai_reports', perm: 'reports.insights' },
          { kind: 'link', to: '/ai-reports/fastest-products', label: 'Fastest Products', icon: Zap, feature: 'ai_reports', perm: 'reports.insights' },
          { kind: 'link', to: '/ai-reports/top-clients',      label: 'Top Client Spend', icon: Trophy, feature: 'ai_reports', modules: ['customers'], perm: 'reports.insights' },
        ],
      },
    ],
  },
]

/** A vehicle business's menu: its own screens plus the shared Users, Roles, Settings and Subscription. */
const vehicleEntries: TopLevelEntry[] = [
  { kind: 'link', to: '/',             label: 'Dashboard',    icon: LayoutDashboard,  roles: ['admin'], anyPerm: ['fleet.view', 'rent.view'] },
  { kind: 'link', to: '/fleet',        label: 'Fleet',        icon: Car,              roles: ['admin'], perm: 'fleet.view' },
  { kind: 'link', to: '/drivers',      label: 'Drivers',      icon: IdCard,           roles: ['admin'], perm: 'fleet.view' },
  { kind: 'link', to: '/assignments',  label: 'Assignments',  icon: Link2,            roles: ['admin'], perm: 'fleet.view' },
  { kind: 'link', to: '/rent',         label: 'Rent',         icon: Wallet,           roles: ['admin'], perm: 'rent.view' },
  { kind: 'link', to: '/vehicle-expenses', label: 'Expenses', icon: Receipt,        roles: ['admin'], perm: 'fleet.view' },
  { kind: 'link', to: '/incidents',    label: 'Incidents',    icon: TriangleAlert,    roles: ['admin'], perm: 'fleet.view' },
  { kind: 'link', to: '/reminders',    label: 'Reminders',    icon: BellRing,         roles: ['admin'], perm: 'fleet.view' },
  { kind: 'link', to: '/vehicle-reports', label: 'Reports',   icon: FileBarChart,     roles: ['admin'], anyPerm: ['fleet.view', 'rent.view'] },
  { kind: 'link', to: '/users',        label: 'Users',        icon: Users,            roles: ['admin'], perm: 'users.manage' },
  { kind: 'link', to: '/roles',        label: 'Roles',        icon: ShieldCheck,      roles: ['admin'], perm: 'roles.manage' },
  { kind: 'link', to: '/settings',     label: 'Settings',     icon: SlidersHorizontal, roles: ['admin'], perm: 'settings.manage' },
  { kind: 'link', to: '/subscription', label: 'Subscription', icon: BadgeCheck,       roles: ['admin'], perm: 'settings.manage' },
]

/** Purchases: into the store (distribution module, admin/store keeper) or a shop (direct_purchase_roles). */
function canPurchase(access: EntitlementsAccess, role: Role): boolean {
  const intoStore = access.hasModule('distribution') && (role === 'admin' || role === 'store_keeper')
  return intoStore || (access.directPurchaseRoles as readonly string[]).includes(role)
}

/** Drops links whose module is off or whose rule hides them, then groups left empty. */
function visibleChildren<T extends NavChild>(
  children: T[], access: EntitlementsAccess, role: Role, can: (key: PermissionKey) => boolean,
): T[] {
  const out: T[] = []
  for (const child of children) {
    if (child.kind === 'link') {
      if (child.modules?.some(m => !access.hasModule(m))) continue
      if (child.visible && !child.visible(access, role)) continue
      if (child.perm && !can(child.perm)) continue
      if (child.anyPerm && !child.anyPerm.some(p => can(p))) continue
      out.push(child)
    } else {
      const kids = visibleChildren(child.children, access, role, can)
      if (kids.length > 0) out.push({ ...child, children: kids })
    }
  }
  return out
}

// ── Recursive helpers ────────────────────────────────────────────────────
function hasActiveDescendant(children: NavChild[], pathname: string): boolean {
  return children.some(child =>
    child.kind === 'link'
      ? pathname.startsWith(child.to)
      : hasActiveDescendant(child.children, pathname),
  )
}

/** Recursively collects the labels of every group (at any depth) that
 * contains the active route, so both a parent and its nested child group
 * auto-open together. Returns whether this subtree itself is active. */
function collectOpenGroups(children: NavChild[], pathname: string, acc: Set<string>): boolean {
  let anyActive = false
  for (const child of children) {
    if (child.kind === 'link') {
      if (pathname.startsWith(child.to)) anyActive = true
    } else {
      const childActive = collectOpenGroups(child.children, pathname, acc)
      if (childActive) {
        acc.add(child.label)
        anyActive = true
      }
    }
  }
  return anyActive
}

// ── Recursive nav node (renders a flat link or a group at any depth) ────
function NavNode({
  entry, access, depth, pathname, openGroups, onToggle, onNavigate,
}: {
  entry: NavChild
  access: EntitlementsAccess
  depth: number
  pathname: string
  openGroups: Set<string>
  onToggle: (label: string) => void
  onNavigate: () => void
}) {
  if (entry.kind === 'link') {
    const Icon = entry.icon
    const lock = entry.feature ? access.lockFor(entry.feature) : null
    return (
      <NavLink
        to={entry.to}
        end={entry.to === '/'}
        onClick={onNavigate}
        title={lock ?? undefined}
        className={({ isActive }) =>
          cn(
            depth === 0
              ? 'flex items-center gap-3 rounded-xl px-3 h-9 text-sm font-medium transition-colors'
              : 'flex items-center gap-2.5 rounded-lg px-3 h-8 text-sm font-medium transition-colors',
            isActive
              ? 'bg-primary-50 text-primary-700'
              : 'text-gray-500 hover:bg-warm-100 hover:text-gray-900',
          )
        }
      >
        {({ isActive }) => (
          <>
            <Icon size={depth === 0 ? 16 : 14} aria-hidden="true" className={isActive ? 'text-primary-600' : 'text-gray-400'} />
            {entry.label}
            {lock && <Lock size={12} data-testid="nav-lock" aria-hidden="true" className="ml-auto text-gray-400" />}
          </>
        )}
      </NavLink>
    )
  }

  const GroupIcon = entry.icon
  const isGroupActive = hasActiveDescendant(entry.children, pathname)
  const isGroupOpen = openGroups.has(entry.label) || isGroupActive

  return (
    <div>
      <button
        type="button"
        onClick={() => onToggle(entry.label)}
        className={cn(
          depth === 0
            ? 'flex w-full items-center gap-3 rounded-xl px-3 h-9 text-sm font-medium transition-colors'
            : 'flex w-full items-center gap-2.5 rounded-lg px-3 h-8 text-sm font-medium transition-colors',
          isGroupActive ? 'text-primary-700' : 'text-gray-500 hover:bg-warm-100 hover:text-gray-900',
        )}
      >
        <GroupIcon size={depth === 0 ? 16 : 14} aria-hidden="true" className={isGroupActive ? 'text-primary-600' : 'text-gray-400'} />
        <span className="flex-1 text-left">{entry.label}</span>
        <ChevronDown
          size={14}
          className={cn('text-gray-400 transition-transform duration-200', isGroupOpen && 'rotate-180')}
        />
      </button>

      {isGroupOpen && (
        <div className="ml-5 mt-0.5 space-y-0.5 border-l border-gray-100 pl-3">
          {entry.children.map(child => (
            <NavNode
              key={child.kind === 'link' ? child.to : child.label}
              entry={child}
              access={access}
              depth={depth + 1}
              pathname={pathname}
              openGroups={openGroups}
              onToggle={onToggle}
              onNavigate={onNavigate}
            />
          ))}
        </div>
      )}
    </div>
  )
}

interface SidebarProps {
  isOpen: boolean
  onClose: () => void
}

export default function Sidebar({ isOpen, onClose }: SidebarProps) {
  const { user } = useAuth()
  const location = useLocation()
  const role: Role = user?.role ?? 'seller'

  const access = useEntitlements()
  const { can } = usePermissions()
  const brand = useBusinessBrand()
  const brandName = brand?.displayName ?? 'Biashara Kidigit'
  // The base role picks the menu layout (data scope); each item's permission decides whether it shows.
  const menu = access.businessType === 'vehicle' ? vehicleEntries : allEntries
  const entries = visibleChildren(
    menu.filter(e => (e.roles as readonly Role[]).includes(role)),
    access,
    role,
    can,
  )

  const [openGroups, setOpenGroups] = useState<Set<string>>(() => {
    const initial = new Set<string>()
    for (const e of allEntries) {
      if (e.kind === 'group') {
        const isActive = collectOpenGroups(e.children, location.pathname, initial)
        if (isActive) initial.add(e.label)
      }
    }
    return initial
  })

  const toggleGroup = (label: string) => {
    setOpenGroups(prev => {
      const next = new Set(prev)
      if (next.has(label)) next.delete(label)
      else next.add(label)
      return next
    })
  }

  return (
    <>
      {/* Mobile backdrop */}
      {isOpen && (
        <div
          className="fixed inset-0 z-30 bg-black/40 lg:hidden"
          onClick={onClose}
          aria-hidden="true"
        />
      )}

      <aside
        className={cn(
          'fixed inset-y-0 left-0 z-40 flex w-64 shrink-0 flex-col bg-white border-r border-warm-200',
          'transition-transform duration-300 ease-in-out',
          'lg:static lg:z-auto lg:translate-x-0',
          isOpen ? 'translate-x-0' : '-translate-x-full',
        )}
        aria-label="Main navigation"
      >
        {/* Brand */}
        <div className="flex h-16 items-center gap-2 px-6 border-b border-warm-100">
          {brand?.logoUrl ? (
            <img src={brand.logoUrl} alt="" className="h-8 w-8 shrink-0 rounded-xl object-contain" />
          ) : (
            <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-xl bg-primary-600">
              <span className="text-xs font-bold text-white">{brand ? brandName.charAt(0).toUpperCase() : 'BK'}</span>
            </div>
          )}
          <div className="min-w-0">
            <p data-testid="sidebar-brand" className="truncate text-sm font-bold text-gray-900 leading-tight">{brandName}</p>
            {brand && <p className="text-xs font-medium text-primary-600 leading-tight">Biashara Kidigit</p>}
          </div>
        </div>

        {/* Nav */}
        <nav className="flex-1 overflow-y-auto scrollbar-thin px-3 py-4 space-y-0.5">
          {entries.map(entry => (
            <NavNode
              key={entry.kind === 'link' ? entry.to : entry.label}
              entry={entry}
              access={access}
              depth={0}
              pathname={location.pathname}
              openGroups={openGroups}
              onToggle={toggleGroup}
              onNavigate={onClose}
            />
          ))}
        </nav>

        {/* User footer */}
        {user && (
          <div className="px-3 pb-4 border-t border-warm-100 pt-3">
            <div className="flex items-center gap-3 rounded-xl bg-warm-50 px-3 py-2.5">
              <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-primary-100 text-xs font-bold text-primary-700">
                {user.name.charAt(0).toUpperCase()}
              </div>
              <div className="min-w-0">
                <p className="truncate text-sm font-semibold text-gray-900">{user.name}</p>
                <p className="truncate text-xs text-gray-400 capitalize">{user.role.replace('_', ' ')}</p>
              </div>
            </div>
          </div>
        )}
      </aside>
    </>
  )
}
