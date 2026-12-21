<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Business;
use App\Models\CustomerOrder;
use App\Models\MachineReading;
use App\Models\Service;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\CounterReconciliation;
use App\Support\GrossProfit;
use App\Support\Permissions;
use App\Support\SaleLines;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->role === 'admin') {
            [$locationId, $shops] = $this->adminShop($request, $user);
            $data = $this->adminData($locationId, $user) + ['location_id' => $locationId, 'shops' => $shops];
        } elseif ($user->role === 'store_keeper') {
            $data = $this->storeKeeperData();
        } else {
            $data = $this->sellerData($user);
        }

        return response()->json(['data' => $data]);
    }

    /**
     * The shop an admin's dashboard shows, and the active shops for the picker.
     *
     * - location_id = a shop id → that shop (an active shop of this business, else 422)
     * - location_id = "all" → every shop; needs consolidated_dashboard (403 plan_feature_locked)
     * - no location_id → every shop with consolidated_dashboard, otherwise the first active shop by name
     *
     * @return array{0: ?int, 1: list<array{id: int, name: string}>}
     */
    private function adminShop(Request $request, User $user): array
    {
        $shops = DB::table('locations')
            ->where('type', 'shop')->where('is_active', true)
            ->orderBy('name')->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn ($row) => ['id' => (int) $row->id, 'name' => $row->name])
            ->values()->all();

        $entitlements = Entitlements::forUser($user);
        $consolidated = $entitlements?->hasFeature('consolidated_dashboard') ?? true;
        $param = $request->query('location_id');

        if ($param === null || $param === '') {
            return [$consolidated ? null : ($shops[0]['id'] ?? null), $shops];
        }

        if ($param === 'all') {
            $entitlements?->assertFeature('consolidated_dashboard');

            return [null, $shops];
        }

        $id = is_string($param) && ctype_digit($param) ? (int) $param : null;
        if ($id === null || ! in_array($id, array_column($shops, 'id'), true)) {
            throw ValidationException::withMessages(['location_id' => 'Choose one of your active shops, or all.']);
        }

        return [$id, $shops];
    }

    /** $locationId null = every shop (the consolidated view); otherwise that shop only. */
    private function adminData(?int $locationId = null, ?User $user = null): array
    {
        $year = now()->year;
        $month = now()->month;

        // Restricts a per-shop breakdown (aliased l) to the chosen shop; $locationId is an int.
        $onlyShop = $locationId === null ? '' : ' AND l.id = '.$locationId;
        $atShop = fn (string $column) => fn ($q) => $q->where($column, $locationId);

        // ── Totals ──────────────────────────────────────────────────────
        $salesToday = (float) DB::table('sales')->when($locationId, $atShop('location_id'))->whereDate('sale_date', today())->where('is_reverted', false)->sum('total_amount');
        $salesMonth = (float) DB::table('sales')->when($locationId, $atShop('location_id'))->whereYear('sale_date', $year)->whereMonth('sale_date', $month)->where('is_reverted', false)->sum('total_amount');
        $expensesMonth = (float) DB::table('expenses')->when($locationId, $atShop('location_id'))->where('business_line', 'shop')->whereYear('expense_date', $year)->whereMonth('expense_date', $month)->sum('amount');
        $pendingDist = DB::table('distributions')->when($locationId, $atShop('to_location_id'))->where('status', 'pending')->count();
        // Batches have no location: expiry alerts stay business-wide.
        $expiryAlerts = DB::table('v_expiry_alerts')->count();
        $lowStockAlerts = DB::table('v_low_stock_alerts')->when($locationId, $atShop('location_id'))->count();

        // ── Profit: sum((unit_price - unit_cost) × quantity) ────────────
        $profitToday = GrossProfit::sum(fn ($q) => $q
            ->when($locationId, $atShop('sales.location_id'))
            ->whereDate('sales.sale_date', today()));

        $profitMonth = GrossProfit::sum(fn ($q) => $q
            ->when($locationId, $atShop('sales.location_id'))
            ->whereYear('sales.sale_date', $year)
            ->whereMonth('sales.sale_date', $month));

        // ── Per-shop breakdowns ─────────────────────────────────────────
        // Profit by shop counts product and (stationery) service lines.
        $saleLines = SaleLines::SQL;
        $salesTodayByShop = DB::select("
            SELECT l.id AS location_id, l.name AS location_name,
                   COALESCE(SUM(s.total_amount), 0)::numeric AS total
            FROM locations l
            LEFT JOIN sales s ON s.location_id = l.id
                AND s.sale_date::date = CURRENT_DATE AND s.is_reverted = false
            WHERE l.is_active = true{$onlyShop}
            GROUP BY l.id, l.name ORDER BY l.name
        ");

        $salesMonthByShop = DB::select("
            SELECT l.id AS location_id, l.name AS location_name,
                   COALESCE(SUM(s.total_amount), 0)::numeric AS total
            FROM locations l
            LEFT JOIN sales s ON s.location_id = l.id
                AND EXTRACT(YEAR FROM s.sale_date) = ? AND EXTRACT(MONTH FROM s.sale_date) = ?
                AND s.is_reverted = false
            WHERE l.is_active = true{$onlyShop}
            GROUP BY l.id, l.name ORDER BY l.name
        ", [$year, $month]);

        $expensesMonthByShop = DB::select("
            SELECT l.id AS location_id, l.name AS location_name,
                   COALESCE(SUM(e.amount), 0)::numeric AS total
            FROM locations l
            LEFT JOIN expenses e ON e.location_id = l.id AND e.business_line = 'shop'
                AND EXTRACT(YEAR FROM e.expense_date) = ? AND EXTRACT(MONTH FROM e.expense_date) = ?
            WHERE l.is_active = true{$onlyShop}
            GROUP BY l.id, l.name ORDER BY l.name
        ", [$year, $month]);

        $profitTodayByShop = DB::select("
            SELECT l.id AS location_id, l.name AS location_name,
                   COALESCE(SUM(li.revenue - li.cost), 0)::numeric AS total
            FROM locations l
            LEFT JOIN sales s ON s.location_id = l.id
                AND s.sale_date::date = CURRENT_DATE AND s.is_reverted = false
            LEFT JOIN {$saleLines} li ON li.sale_id = s.id
            WHERE l.is_active = true{$onlyShop}
            GROUP BY l.id, l.name ORDER BY l.name
        ");

        $profitMonthByShop = DB::select("
            SELECT l.id AS location_id, l.name AS location_name,
                   COALESCE(SUM(li.revenue - li.cost), 0)::numeric AS total
            FROM locations l
            LEFT JOIN sales s ON s.location_id = l.id
                AND EXTRACT(YEAR FROM s.sale_date) = ? AND EXTRACT(MONTH FROM s.sale_date) = ?
                AND s.is_reverted = false
            LEFT JOIN {$saleLines} li ON li.sale_id = s.id
            WHERE l.is_active = true{$onlyShop}
            GROUP BY l.id, l.name ORDER BY l.name
        ", [$year, $month]);

        $assetValue = (float) DB::table('v_current_stock as cs')
            ->join('locations as l', 'l.id', '=', 'cs.location_id')
            ->when($locationId, $atShop('l.id'))->where('l.type', 'shop')
            ->where('l.is_active', true)
            ->selectRaw('COALESCE(SUM(GREATEST(cs.current_stock, 0) * cs.latest_cost), 0) as total')
            ->value('total');

        $assetValueByShop = DB::select("
            SELECT l.id AS location_id, l.name AS location_name,
                   COALESCE(SUM(GREATEST(cs.current_stock, 0) * cs.latest_cost), 0)::numeric AS total
            FROM locations l
            LEFT JOIN v_current_stock cs ON cs.location_id = l.id
            WHERE l.type = 'shop' AND l.is_active = true{$onlyShop}
            GROUP BY l.id, l.name ORDER BY l.name
        ");

        $storeAssetValue = (float) DB::table('v_current_stock as cs')
            ->join('locations as l', 'l.id', '=', 'cs.location_id')
            ->where('l.type', 'store')
            ->where('l.is_active', true)
            ->selectRaw('COALESCE(SUM(GREATEST(cs.current_stock, 0) * cs.latest_cost), 0) as total')
            ->value('total');

        $storeAssetValueByLocation = DB::select("
            SELECT l.id AS location_id, l.name AS location_name,
                   COALESCE(SUM(GREATEST(cs.current_stock, 0) * cs.latest_cost), 0)::numeric AS total
            FROM locations l
            LEFT JOIN v_current_stock cs ON cs.location_id = l.id
            WHERE l.type = 'store' AND l.is_active = true
            GROUP BY l.id, l.name ORDER BY l.name
        ");

        // ── Saloon Center ───────────────────────────────────────────────
        $saloonSalesToday = (float) DB::table('saloon_sales')->when($locationId, $atShop('location_id'))->whereDate('sale_date', today())->sum('amount');
        $saloonSalesMonth = (float) DB::table('saloon_sales')->when($locationId, $atShop('location_id'))->whereYear('sale_date', $year)->whereMonth('sale_date', $month)->sum('amount');
        $saloonExpensesMonth = (float) DB::table('expenses')
            ->when($locationId, $atShop('location_id'))->where('business_line', 'saloon')
            ->whereYear('expense_date', $year)->whereMonth('expense_date', $month)
            ->sum('amount');

        $saloonSalesTodayByShop = DB::select("
            SELECT l.id AS location_id, l.name AS location_name,
                   COALESCE(SUM(ss.amount), 0)::numeric AS total
            FROM locations l
            LEFT JOIN saloon_sales ss ON ss.location_id = l.id AND ss.sale_date::date = CURRENT_DATE
            WHERE l.type = 'shop' AND l.is_active = true{$onlyShop}
            GROUP BY l.id, l.name ORDER BY l.name
        ");

        $saloonSalesMonthByShop = DB::select("
            SELECT l.id AS location_id, l.name AS location_name,
                   COALESCE(SUM(ss.amount), 0)::numeric AS total
            FROM locations l
            LEFT JOIN saloon_sales ss ON ss.location_id = l.id
                AND EXTRACT(YEAR FROM ss.sale_date) = ? AND EXTRACT(MONTH FROM ss.sale_date) = ?
            WHERE l.type = 'shop' AND l.is_active = true{$onlyShop}
            GROUP BY l.id, l.name ORDER BY l.name
        ", [$year, $month]);

        $saloonExpensesMonthByShop = DB::select("
            SELECT l.id AS location_id, l.name AS location_name,
                   COALESCE(SUM(e.amount), 0)::numeric AS total
            FROM locations l
            LEFT JOIN expenses e ON e.location_id = l.id AND e.business_line = 'saloon'
                AND EXTRACT(YEAR FROM e.expense_date) = ? AND EXTRACT(MONTH FROM e.expense_date) = ?
            WHERE l.type = 'shop' AND l.is_active = true{$onlyShop}
            GROUP BY l.id, l.name ORDER BY l.name
        ", [$year, $month]);

        $saloonAssetValue = (float) DB::table('saloon_tools as st')
            ->join('locations as l', 'l.id', '=', 'st.location_id')
            ->when($locationId, $atShop('l.id'))->where('l.type', 'shop')->where('l.is_active', true)
            ->selectRaw('COALESCE(SUM(st.quantity * st.unit_cost), 0) as total')
            ->value('total');

        $saloonAssetValueByShop = DB::select("
            SELECT l.id AS location_id, l.name AS location_name,
                   COALESCE(SUM(st.quantity * st.unit_cost), 0)::numeric AS total
            FROM locations l
            LEFT JOIN saloon_tools st ON st.location_id = l.id
            WHERE l.type = 'shop' AND l.is_active = true{$onlyShop}
            GROUP BY l.id, l.name ORDER BY l.name
        ");

        $saloonProfitTodayByShop = collect($saloonSalesTodayByShop)->map(fn ($row) => (object) [
            'location_id' => $row->location_id, 'location_name' => $row->location_name, 'total' => (float) $row->total * 0.75,
        ]);
        $saloonProfitMonthByShop = collect($saloonSalesMonthByShop)->map(fn ($row) => (object) [
            'location_id' => $row->location_id, 'location_name' => $row->location_name, 'total' => (float) $row->total * 0.75,
        ]);

        $fmt = fn (float $v) => number_format($v, 2, '.', '');

        $fmtShop = fn ($row) => [
            'location_id' => $row->location_id,
            'location_name' => $row->location_name,
            'total' => $fmt((float) $row->total),
        ];

        return [
            'role' => 'admin',
            'sales' => [
                'today' => $fmt($salesToday),
                'today_by_shop' => collect($salesTodayByShop)->map($fmtShop)->values(),
                'this_month' => $fmt($salesMonth),
                'this_month_by_shop' => collect($salesMonthByShop)->map($fmtShop)->values(),
                'top_shops_month' => $this->topShopsThisMonth(),
            ],
            'expenses' => [
                'this_month' => $fmt($expensesMonth),
                'this_month_by_shop' => collect($expensesMonthByShop)->map($fmtShop)->values(),
            ],
            'profit' => [
                'today' => $fmt($profitToday),
                'today_by_shop' => collect($profitTodayByShop)->map($fmtShop)->values(),
                'this_month' => $fmt($profitMonth),
                'this_month_by_shop' => collect($profitMonthByShop)->map($fmtShop)->values(),
            ],
            'asset_value' => [
                'total' => $fmt($assetValue),
                'by_shop' => collect($assetValueByShop)->map($fmtShop)->values(),
            ],
            'store_asset_value' => [
                'total' => $fmt($storeAssetValue),
                'by_location' => collect($storeAssetValueByLocation)->map($fmtShop)->values(),
            ],
            'saloon' => [
                'sales' => [
                    'today' => $fmt($saloonSalesToday),
                    'today_by_shop' => collect($saloonSalesTodayByShop)->map($fmtShop)->values(),
                    'this_month' => $fmt($saloonSalesMonth),
                    'this_month_by_shop' => collect($saloonSalesMonthByShop)->map($fmtShop)->values(),
                ],
                'profit' => [
                    'today' => $fmt($saloonSalesToday * 0.75),
                    'today_by_shop' => $saloonProfitTodayByShop->map($fmtShop)->values(),
                    'this_month' => $fmt($saloonSalesMonth * 0.75),
                    'this_month_by_shop' => $saloonProfitMonthByShop->map($fmtShop)->values(),
                ],
                'expenses' => [
                    'this_month' => $fmt($saloonExpensesMonth),
                    'this_month_by_shop' => collect($saloonExpensesMonthByShop)->map($fmtShop)->values(),
                ],
                'asset_value' => [
                    'total' => $fmt($saloonAssetValue),
                    'by_shop' => collect($saloonAssetValueByShop)->map($fmtShop)->values(),
                ],
            ],
            'distributions' => ['pending' => (int) $pendingDist],
            'stock' => [
                'expiry_alerts' => (int) $expiryAlerts,
                'low_stock_alerts' => (int) $lowStockAlerts,
            ],
            'users' => ['active' => $this->activeUsersInBusiness()],
        ] + (Permissions::businessType(BusinessContext::id()) === 'stationery' ? ['stationery' => $this->stationeryData($locationId, $user)] : []);
    }

    /**
     * Stationery: sales split into products and services (line totals, before sale discounts),
     * and this month's services by activity.
     */
    private function stationeryData(?int $locationId, ?User $user): array
    {
        $seesEquipment = $user?->hasPermission('equipment.manage') ?? false;
        $year = now()->year;
        $month = now()->month;
        $inShop = fn ($q) => $q->when($locationId, fn ($q) => $q->where('s.location_id', $locationId))->where('s.is_reverted', false);
        $today = fn ($q) => $q->whereDate('s.sale_date', today());
        $thisMonth = fn ($q) => $q->whereYear('s.sale_date', $year)->whereMonth('s.sale_date', $month);
        $products = fn (callable $period) => (float) DB::table('sale_items as si')->join('sales as s', 's.id', '=', 'si.sale_id')
            ->tap($inShop)->tap($period)->sum(DB::raw('si.unit_price * si.quantity'));
        $services = fn (callable $period) => (float) DB::table('sale_services as ss')->join('sales as s', 's.id', '=', 'ss.sale_id')
            ->tap($inShop)->tap($period)->sum(DB::raw('ss.unit_price * ss.quantity'));
        $fmt = fn (float $v) => number_format($v, 2, '.', '');

        $byActivity = DB::table('sale_services as ss')
            ->join('sales as s', 's.id', '=', 'ss.sale_id')
            ->join('services as sv', 'sv.id', '=', 'ss.service_id')
            ->tap($inShop)->tap($thisMonth)
            ->groupBy('sv.activity')
            ->selectRaw('sv.activity, COUNT(*) AS lines, SUM(ss.unit_price * ss.quantity) AS revenue, SUM(ss.unit_price * ss.quantity - ss.material_cost) AS profit')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($row) => [
                'activity' => $row->activity,
                'label' => Service::ACTIVITIES[$row->activity] ?? $row->activity,
                'lines' => (int) $row->lines,
                'revenue' => $fmt((float) $row->revenue),
                'profit' => $fmt((float) $row->profit),
            ])->values();

        // Equipment (P2-1): book value of assets in use, and maintenance due within 7 days or past.
        // Only for equipment.manage (a custom admin-based role may not have it).
        $assets = ! $seesEquipment ? collect() : Asset::query()
            ->where('status', '!=', 'retired')
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->addSelect(['assets.*', 'next_due_on' => AssetController::latestNextDue()])
            ->get();
        $due = $assets->filter(fn ($a) => $a->next_due_on !== null && $a->next_due_on <= today()->addDays(7)->toDateString())
            ->sortBy('next_due_on')
            ->map(fn ($a) => ['asset_id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'next_due_on' => $a->next_due_on, 'overdue' => $a->next_due_on < today()->toDateString()])
            ->values();

        return ($user?->hasPermission('orders.manage') && Entitlements::forUser($user)?->hasModule('customers') !== false ? ['orders' => $this->orderSummary($locationId)] : [])
            + ($user?->hasPermission('wastage.approve') ? ['wastage' => [
                'pending' => DB::table('wastage_entries')->where('status', 'pending')->when($locationId, fn ($q) => $q->where('location_id', $locationId))->count(),
                'this_month_cost' => $fmt((float) DB::table('wastage_entries')->where('status', 'approved')
                    ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
                    ->whereYear('entry_date', $year)->whereMonth('entry_date', $month)->sum('total_cost')),
            ]] : [])
            + ($user?->hasPermission('counters.review') ? ['counters' => $this->counterSummary($locationId)] : [])
            + ($seesEquipment ? ['equipment' => [
                'asset_value' => $fmt((float) $assets->sum(fn ($a) => (float) $a->bookValue())),
                'maintenance_due' => $due,
            ]] : []) + [
                'today' => ['products' => $fmt($products($today)), 'services' => $fmt($services($today))],
                'this_month' => ['products' => $fmt($products($thisMonth)), 'services' => $fmt($services($thisMonth))],
                'services_by_activity_month' => $byActivity,
            ];
    }

    /**
     * Customer orders (P2-4): orders being worked on, orders due today or late, and customer debt
     * (completed or delivered orders less their payments).
     */
    private function orderSummary(?int $locationId): array
    {
        $orders = CustomerOrder::with('payments')
            ->whereIn('status', ['confirmed', 'in_progress', ...CustomerOrder::DEBT])
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->get();
        $working = $orders->whereIn('status', ['confirmed', 'in_progress']);
        $owing = $orders->whereIn('status', CustomerOrder::DEBT)->filter(fn ($o) => bccomp($o->balance(), '0', 2) > 0);
        $late = fn ($o) => $o->due_date !== null && $o->due_date->lte(today());

        return [
            'open' => $working->count(),
            'due' => $working->filter($late)->count() + $owing->filter(fn ($o) => $o->due_date !== null && $o->due_date->lt(today()))->count(),
            'debt' => number_format((float) $owing->sum(fn ($o) => (float) $o->balance()), 2, '.', ''),
        ];
    }

    /**
     * Machine counters (P2-2): today's unaccounted pages and their value (closed readings), and how
     * many readings of the last 60 days wait for review.
     */
    private function counterSummary(?int $locationId): array
    {
        $tolerance = CounterReconciliation::tolerance(Business::findOrFail(BusinessContext::id()));
        $readings = MachineReading::with('asset')
            ->whereNull('reviewed_at')->whereNotNull('closing')
            ->where('reading_date', '>=', today()->subDays(60)->toDateString())
            ->when($locationId, fn ($q) => $q->whereHas('asset', fn ($a) => $a->where('location_id', $locationId)))
            ->get()
            ->map(fn (MachineReading $r) => ['today' => $r->reading_date->isToday()] + CounterReconciliation::figures($r, $r->asset, $tolerance));
        $today = $readings->where('today', true);

        return [
            'today_unaccounted_pages' => (int) $today->sum(fn ($f) => max($f['unaccounted'], 0)),
            'today_value' => number_format((float) $today->sum(fn ($f) => (float) ($f['value'] ?? 0)), 2, '.', ''),
            'needs_review' => $readings->where('status', 'needs_review')->count(),
        ];
    }

    /**
     * users is not row-level-secured (login needs it before any business context), so a raw
     * query here would count every business. Count only the current business; none without one.
     */
    private function activeUsersInBusiness(): int
    {
        $businessId = BusinessContext::id();

        return $businessId === null ? 0 : DB::table('users')
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->count();
    }

    private function storeKeeperData(): array
    {
        $pendingDist = DB::table('distributions')->where('status', 'pending')->count();
        $thisWeekDist = DB::table('distributions')->whereBetween('distributed_at', [now()->startOfWeek(), now()->endOfWeek()])->count();
        $purchasesMonth = DB::table('purchases')->whereNull('deleted_at')->whereYear('purchase_date', now()->year)->whereMonth('purchase_date', now()->month)->count();
        $expiryAlerts = DB::table('v_expiry_alerts')->count();
        $lowStockAlerts = DB::table('v_low_stock_alerts')->count();

        return [
            'role' => 'store_keeper',
            'distributions' => [
                'pending' => (int) $pendingDist,
                'this_week' => (int) $thisWeekDist,
            ],
            'purchases' => ['this_month_count' => (int) $purchasesMonth],
            'stock' => [
                'expiry_alerts' => (int) $expiryAlerts,
                'low_stock_alerts' => (int) $lowStockAlerts,
            ],
        ];
    }

    /**
     * Top 4 shops of the current month in the caller's business, ranked by
     * the accumulated value of their non-reverted sales. Shown to admins and sellers.
     *
     * Sellers can only read their own shop's sales under RLS, so the ranking
     * is computed as admin inside the same business (BusinessContext::run
     * restores the caller's role afterwards). Only shop names and totals leave
     * this method.
     *
     * @return list<array{rank: int, location_id: int, name: string, total: string}>
     */
    private function topShopsThisMonth(): array
    {
        $businessId = BusinessContext::id();
        if ($businessId === null) {
            return [];
        }

        $rows = BusinessContext::run($businessId, fn () => DB::select('
            SELECT l.id AS location_id, l.name, SUM(s.total_amount) AS total
            FROM sales s
            JOIN locations l ON l.id = s.location_id AND l.business_id = s.business_id
            WHERE s.business_id = ?
              AND s.is_reverted = false
              AND EXTRACT(YEAR FROM s.sale_date) = ?
              AND EXTRACT(MONTH FROM s.sale_date) = ?
            GROUP BY l.id, l.name
            HAVING SUM(s.total_amount) > 0
            ORDER BY total DESC, l.name ASC
            LIMIT 4
        ', [$businessId, now()->year, now()->month]));

        return collect($rows)->values()->map(fn ($row, $i) => [
            'rank' => $i + 1,
            'location_id' => (int) $row->location_id,
            'name' => $row->name,
            'total' => number_format((float) $row->total, 2, '.', ''),
        ])->all();
    }

    private function sellerData(User $user): array
    {
        $locationId = $user->location_id;

        $salesToday = DB::table('sales')->where('location_id', $locationId)->whereDate('sale_date', today())->where('is_reverted', false)->sum('total_amount');
        $salesCountToday = DB::table('sales')->where('location_id', $locationId)->whereDate('sale_date', today())->where('is_reverted', false)->count();

        $reconciliationPending = ! DB::table('reconciliations')
            ->where('location_id', $locationId)
            ->where('seller_id', $user->id)
            ->whereDate('reconciliation_date', today())
            ->exists();

        $lowStockCount = DB::table('v_low_stock_alerts')
            ->where('location_id', $locationId)
            ->count();

        $lastAttendance = DB::table('attendance')
            ->where('user_id', $user->id)
            ->whereDate('recorded_at', today())
            ->orderByDesc('recorded_at')
            ->value('action');

        return [
            'role' => 'seller',
            'sales_today' => number_format((float) $salesToday, 2, '.', ''),
            'sales_count_today' => (int) $salesCountToday,
            'reconciliation_pending' => $reconciliationPending,
            'low_stock_count' => (int) $lowStockCount,
            'attendance_today' => $lastAttendance,
            'top_shops_month' => $this->topShopsThisMonth(),
        ];
    }
}
