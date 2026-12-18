<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Stationery material use: what each service took from stock in a period, by product, with its
 * cost at the average cost when it was used. Counts sales that are not reverted, by sale date.
 * Needs reports.sales (it shows costs).
 */
class MaterialUseController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('reports.sales')) {
            return Permissions::deniedResponse('reports.sales');
        }
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
        ]);
        $from = $data['from'] ?? now()->startOfMonth()->toDateString();
        $to = $data['to'] ?? now()->toDateString();

        $rows = DB::table('stock_movements as m')
            ->join('sale_services as ss', 'ss.id', '=', 'm.reference_id')
            ->join('sales as s', 's.id', '=', 'ss.sale_id')
            ->join('services as sv', 'sv.id', '=', 'ss.service_id')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('m.reference_type', 'sale_service')
            ->where('m.movement_type', 'service_use')
            ->where('s.is_reverted', false)
            ->whereBetween('s.sale_date', [$from, $to])
            ->when($data['location_id'] ?? null, fn ($q, $id) => $q->where('s.location_id', $id))
            ->groupBy('sv.id', 'sv.name', 'p.id', 'p.name', 'p.unit')
            ->orderBy('sv.name')->orderBy('p.name')
            ->selectRaw('sv.id AS service_id, sv.name AS service_name, p.id AS product_id, p.name AS product_name, p.unit,
                -SUM(m.quantity) AS quantity, -SUM(m.quantity * m.unit_cost) AS cost')
            ->get();

        $fmt = fn (float $v, int $dp = 2) => number_format($v, $dp, '.', '');
        $byProduct = $rows->groupBy('product_id')->map(fn ($g) => [
            'product_id' => (int) $g->first()->product_id,
            'product_name' => $g->first()->product_name,
            'unit' => $g->first()->unit,
            'quantity' => $fmt((float) $g->sum('quantity'), 3),
            'cost' => $fmt((float) $g->sum('cost')),
        ])->sortBy('product_name')->values();

        return response()->json(['data' => [
            'period' => ['from' => $from, 'to' => $to],
            'rows' => $rows->map(fn ($r) => [
                'service_id' => (int) $r->service_id,
                'service_name' => $r->service_name,
                'product_id' => (int) $r->product_id,
                'product_name' => $r->product_name,
                'unit' => $r->unit,
                'quantity' => $fmt((float) $r->quantity, 3),
                'cost' => $fmt((float) $r->cost),
            ])->values(),
            'by_product' => $byProduct,
            'total_cost' => $fmt((float) $rows->sum('cost')),
        ]]);
    }
}
