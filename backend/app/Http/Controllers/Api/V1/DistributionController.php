<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreDistributionRequest;
use App\Models\Distribution;
use App\Models\DistributionItem;
use App\Models\Location;
use App\Models\StockMovement;
use App\Rules\Quantity;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DistributionController extends Controller
{
    private const FIELDS = ['id', 'from_location_id', 'to_location_id', 'distributed_by',
        'confirmed_by', 'status', 'distributed_at', 'confirmed_at', 'notes'];

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Distribution::class);
        $status = $request->query('status');
        $distributions = Distribution::with('toLocation')
            ->when(in_array($status, ['pending', 'confirmed', 'discrepancy', 'cancelled'], true), fn ($q) => $q->where('status', $status))
            ->latest()
            ->paginate(50);

        return response()->json($distributions->through(fn ($d) => array_merge(
            $d->only(self::FIELDS),
            ['to_location_name' => $d->toLocation?->name],
        )));
    }

    public function pending(): JsonResponse
    {
        $this->authorize('viewAny', Distribution::class);
        $user = auth()->user();

        $pending = Distribution::with('toLocation')
            ->withCount('items')
            ->where('status', 'pending')
            ->when($user->role === 'seller', fn ($q) => $q->where('to_location_id', $user->location_id))
            ->orderBy('distributed_at')
            ->get();

        return response()->json([
            'count' => $pending->count(),
            'data'  => $pending->map(fn ($d) => [
                'id'               => $d->id,
                'to_location_name' => $d->toLocation?->name,
                'distributed_at'   => $d->distributed_at,
                'items_count'      => $d->items_count,
            ]),
        ]);
    }

    public function show(Distribution $distribution): JsonResponse
    {
        $this->authorize('viewAny', Distribution::class);
        $distribution->load('toLocation', 'items.product');

        return response()->json(['data' => array_merge(
            $distribution->only(self::FIELDS),
            ['to_location_name' => $distribution->toLocation?->name],
            ['items' => $distribution->items->map(fn ($i) => [
                'id'                => $i->id,
                'product_id'        => $i->product_id,
                'product_name'      => $i->product?->name ?? '—',
                'measure'           => $i->product?->measure ?? 'piece',
                'quantity_sent'     => $i->quantity_sent,
                'quantity_received' => $i->quantity_received,
            ])],
        )]);
    }

    public function suggestedMovements(): JsonResponse
    {
        $this->authorize('create', Distribution::class);

        $rows = DB::select("
            WITH avg_sales AS (
                SELECT si.product_id, s.location_id, SUM(si.quantity)::decimal / 90 AS avg_daily
                FROM sale_items si
                JOIN sales s ON s.id = si.sale_id
                WHERE s.sale_date >= CURRENT_DATE - 90 AND s.is_reverted = false
                GROUP BY si.product_id, s.location_id
            )
            SELECT
                p.id AS product_id,
                p.name AS product_name,
                p.measure,
                cat.name AS category_name,
                l.id AS location_id,
                l.name AS location_name,
                COALESCE(av.avg_daily, 0) AS avg_daily_sales,
                COALESCE(cs.current_stock, 0) AS current_stock
            FROM products p
            LEFT JOIN categories cat ON cat.id = p.category_id
            CROSS JOIN locations l
            LEFT JOIN avg_sales av ON av.product_id = p.id AND av.location_id = l.id
            LEFT JOIN v_current_stock cs ON cs.product_id = p.id AND cs.location_id = l.id
            WHERE p.is_active = true AND l.is_active = true AND l.type = 'shop'
              AND (COALESCE(av.avg_daily, 0) > 0 OR COALESCE(cs.current_stock, 0) > 0)
        ");

        $byProduct = collect($rows)->groupBy('product_id');
        $suggestions = [];

        foreach ($byProduct as $productRows) {
            $deficits = [];
            $surpluses = [];

            foreach ($productRows as $r) {
                $avgDaily = (float) $r->avg_daily_sales;
                $stock = (float) $r->current_stock;
                $daysOfCover = $avgDaily > 0 ? $stock / $avgDaily : null;

                if ($avgDaily > 0 && $daysOfCover <= 15) {
                    $deficits[] = ['row' => $r, 'days' => $daysOfCover];
                } elseif ($stock > 0 && ($avgDaily === 0.0 || $daysOfCover >= 60)) {
                    $surpluses[] = ['row' => $r, 'days' => $daysOfCover];
                }
            }

            if (! $deficits || ! $surpluses) {
                continue;
            }

            usort($deficits, fn ($a, $b) => $a['days'] <=> $b['days']);
            usort($surpluses, fn ($a, $b) => ($b['days'] ?? PHP_FLOAT_MAX) <=> ($a['days'] ?? PHP_FLOAT_MAX));

            $dest = $deficits[0]['row'];
            $src = $surpluses[0]['row'];

            $targetSrc = (float) $src->avg_daily_sales * 30;
            $excessSrc = (float) $src->current_stock - $targetSrc;

            $targetDest = (float) $dest->avg_daily_sales * 30;
            $shortfallDest = $targetDest - (float) $dest->current_stock;

            // Whole numbers, rounded up; the 6-decimal round first drops float noise (9.0000001 must not become 10).
            $qty = (int) ceil(round(max(min($excessSrc, $shortfallDest), 0), 6));

            if ($qty > 0) {
                $suggestions[] = [
                    'product_id' => (int) $src->product_id,
                    'product_name' => $src->product_name,
                    'measure' => $src->measure,
                    'category_name' => $src->category_name,
                    'from_location_id' => (int) $src->location_id,
                    'from_location_name' => $src->location_name,
                    'from_days_of_cover' => $surpluses[0]['days'] !== null ? (int) round($surpluses[0]['days']) : null,
                    'to_location_id' => (int) $dest->location_id,
                    'to_location_name' => $dest->location_name,
                    'to_days_of_cover' => (int) round($deficits[0]['days']),
                    'suggested_qty' => $qty,
                ];
            }
        }

        usort($suggestions, fn ($a, $b) => $b['suggested_qty'] <=> $a['suggested_qty']);

        return response()->json(['data' => array_values($suggestions)]);
    }

    public function store(StoreDistributionRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $fromLocationId = $validated['from_location_id']
            ?? Location::where('type', 'store')->firstOrFail()->id;

        // Store → shop works on every plan; a shop source (shop-to-shop) needs branch_transfers.
        if (isset($validated['from_location_id'])
            && Location::whereKey($fromLocationId)->value('type') === 'shop') {
            Entitlements::forUser($user)?->assertFeature('branch_transfers');
        }

        if (isset($validated['from_location_id'])) {
            foreach ($validated['items'] as $item) {
                $currentStock = Quantity::normalize(DB::table('v_current_stock')
                    ->where('product_id', $item['product_id'])
                    ->where('location_id', $fromLocationId)
                    ->value('current_stock') ?? '0');
                $requested = Quantity::normalize($item['quantity_sent']);

                if (bccomp($requested, $currentStock, 3) > 0) {
                    abort(422, "Insufficient stock for product #{$item['product_id']}: have ".Quantity::display($currentStock).', requested '.Quantity::display($requested).'.');
                }
            }
        }

        $distribution = DB::transaction(function () use ($validated, $user, $fromLocationId) {
            $distribution = Distribution::create([
                'from_location_id' => $fromLocationId,
                'to_location_id' => $validated['to_location_id'],
                'distributed_by' => $user->id,
                'status' => 'pending',
                'distributed_at' => $validated['distributed_at'],
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($validated['items'] as $item) {
                $sent = Quantity::normalize($item['quantity_sent']);

                DistributionItem::create([
                    'distribution_id' => $distribution->id,
                    'product_id' => $item['product_id'],
                    'batch_id' => $item['batch_id'] ?? null,
                    'quantity_sent' => $sent,
                ]);

                StockMovement::create([
                    'product_id' => $item['product_id'],
                    'location_id' => $fromLocationId,
                    'movement_type' => 'distribution_out',
                    'quantity' => bcmul($sent, '-1', 3),
                    'reference_type' => 'distribution',
                    'reference_id' => $distribution->id,
                    'batch_id' => $item['batch_id'] ?? null,
                    'unit_cost' => 0,
                    'performed_by' => $user->id,
                ]);
            }

            return $distribution;
        });

        return response()->json(['data' => $distribution->only(self::FIELDS)], 201);
    }
}
