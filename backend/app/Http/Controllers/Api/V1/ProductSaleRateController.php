<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Sale rate per product: units sold and revenue in a date range (all shops or one), with each
 * product's percentage of the range's total units and total revenue. Reverted sales are excluded;
 * revenue is quantity x unit price (sale-level discounts are not spread over items).
 */
class ProductSaleRateController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->hasPermission('reports.insights'), 403);
        $validated = $request->validate([
            'from'        => ['required', 'date'],
            'to'          => ['required', 'date', 'after_or_equal:from'],
            'location_id' => ['nullable', 'integer'],
        ]);
        $locationId = $validated['location_id'] ?? null;
        $params = [$validated['from'], $validated['to'], $locationId, $locationId];

        $rows = DB::select('
            SELECT p.id AS product_id, p.name AS product_name, p.measure, c.name AS category_name,
                   SUM(si.quantity) AS units_sold,
                   SUM(si.quantity * si.unit_price) AS revenue,
                   COUNT(DISTINCT s.id) AS sales_count
            FROM sales s
            JOIN sale_items si ON si.sale_id = s.id
            JOIN products p ON p.id = si.product_id
            LEFT JOIN categories c ON c.id = p.category_id
            WHERE s.is_reverted = false
              AND s.sale_date::date BETWEEN ? AND ?
              AND (?::bigint IS NULL OR s.location_id = ?::bigint)
            GROUP BY p.id, p.name, p.measure, c.name
            ORDER BY units_sold DESC, revenue DESC, p.name
        ', $params);

        $salesCount = (int) DB::selectOne('
            SELECT COUNT(DISTINCT s.id) AS n
            FROM sales s JOIN sale_items si ON si.sale_id = s.id
            WHERE s.is_reverted = false
              AND s.sale_date::date BETWEEN ? AND ?
              AND (?::bigint IS NULL OR s.location_id = ?::bigint)
        ', $params)->n;

        $totalUnits = array_sum(array_map(fn ($r) => (float) $r->units_sold, $rows));
        $totalRevenue = array_sum(array_map(fn ($r) => (float) $r->revenue, $rows));
        $fmt = fn ($v) => number_format((float) $v, 2, '.', '');
        $pct = fn (float $part, float $whole) => $whole > 0 ? round($part / $whole * 100, 2) : 0.0;

        return response()->json([
            'data' => array_map(fn ($r) => [
                'product_id'    => (int) $r->product_id,
                'product_name'  => $r->product_name,
                'measure'       => $r->measure,
                'category_name' => $r->category_name,
                'units_sold'    => $fmt($r->units_sold),
                'units_pct'     => $pct((float) $r->units_sold, $totalUnits),
                'revenue'       => $fmt($r->revenue),
                'revenue_pct'   => $pct((float) $r->revenue, $totalRevenue),
                'sales_count'   => (int) $r->sales_count,
            ], $rows),
            'meta' => [
                'total_units'   => $fmt($totalUnits),
                'total_revenue' => $fmt($totalRevenue),
                'sales_count'   => $salesCount,
                'product_count' => count($rows),
            ],
        ]);
    }
}
