<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PnlController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Permissions::has, not hasPermission: the route had no check, so a user without a
        // business (super admin) keeps reaching it as before.
        if (! Permissions::has($request->user(), 'reports.pnl')) {
            return Permissions::deniedResponse('reports.pnl');
        }

        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
        ]);

        $user = $request->user();
        $from = $request->input('from', now()->startOfMonth()->toDateString());
        $to = $request->input('to', now()->toDateString());
        $locationId = (int) $request->input('location_id');

        // Sellers are always scoped to their own location
        if ($user->role === 'seller') {
            $locationId = $user->location_id;
        }

        // Revenue & COGS from non-reverted sale_items
        $salesQuery = DB::table('sale_items as si')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->whereBetween('s.sale_date', [$from, $to])
            ->where('s.is_reverted', false);

        if ($locationId) {
            $salesQuery->where('s.location_id', $locationId);
        }

        $revenue = (string) number_format(
            (float) $salesQuery->sum(DB::raw('si.unit_price * si.quantity')), 2, '.', ''
        );
        $cogs = (string) number_format(
            (float) $salesQuery->sum(DB::raw('si.unit_cost * si.quantity')), 2, '.', ''
        );

        // Stationery service lines: their price is revenue, their materials are cost of sales.
        $services = DB::table('sale_services as ss')
            ->join('sales as s', 's.id', '=', 'ss.sale_id')
            ->whereBetween('s.sale_date', [$from, $to])
            ->where('s.is_reverted', false)
            ->when($locationId, fn ($q) => $q->where('s.location_id', $locationId))
            ->selectRaw('COALESCE(SUM(ss.unit_price * ss.quantity), 0) AS revenue, COALESCE(SUM(ss.material_cost), 0) AS cost')
            ->first();
        $revenue = number_format((float) $revenue + (float) $services->revenue, 2, '.', '');
        $cogs = number_format((float) $cogs + (float) $services->cost, 2, '.', '');

        // Operating expenses
        $expenseQuery = DB::table('expenses')
            ->where('business_line', 'shop')
            ->whereBetween('expense_date', [$from, $to]);

        if ($locationId) {
            $expenseQuery->where('location_id', $locationId);
        }

        $totalExpenses = (string) number_format(
            (float) $expenseQuery->sum('amount'), 2, '.', ''
        );

        $expenseBreakdown = DB::table('expenses')
            ->where('business_line', 'shop')
            ->whereBetween('expense_date', [$from, $to])
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->select('category', DB::raw('SUM(amount) as total'))
            ->groupBy('category')
            ->orderBy('category')
            ->get()
            ->map(fn ($row) => [
                'category' => $row->category,
                'total' => number_format((float) $row->total, 2, '.', ''),
            ]);

        // Stationery: approved wastage is a cost of its own (materials lost, not sold). 0 elsewhere.
        $wastage = number_format((float) DB::table('wastage_entries')
            ->where('status', 'approved')
            ->whereBetween('entry_date', [$from, $to])
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->sum('total_cost'), 2, '.', '');

        $grossProfit = bcsub($revenue, $cogs, 2);
        $netProfit = bcsub(bcsub($grossProfit, $totalExpenses, 2), $wastage, 2);

        return response()->json([
            'data' => [
                'location_id' => $locationId ?: null,
                'period' => ['from' => $from, 'to' => $to],
                'revenue' => $revenue,
                'cost_of_goods_sold' => $cogs,
                'gross_profit' => $grossProfit,
                'expenses' => $totalExpenses,
                'wastage' => $wastage,
                'net_profit' => $netProfit,
                'expense_breakdown' => $expenseBreakdown,
            ],
        ]);
    }
}
