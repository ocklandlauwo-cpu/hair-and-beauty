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
use App\Support\StockLock;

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
                $avgDaily = (string) $r->avg_daily_sales;
                $stock = (string) $r->current_stock;
                $hasSales = bccomp($avgDaily, '0', 12) > 0;
                $daysOfCover = $hasSales ? bcdiv($stock, $avgDaily, 10) : null;

                if ($hasSales && bccomp($daysOfCover, '15', 10) <= 0) {
                    $deficits[] = ['row' => $r, 'days' => $daysOfCover];
                } elseif (bccomp($stock, '0', 12) > 0 && (! $hasSales || bccomp($daysOfCover, '60', 10) >= 0)) {
                    $surpluses[] = ['row' => $r, 'days' => $daysOfCover];
                }
            }

            if (! $deficits || ! $surpluses) {
                continue;
            }

            // No sales means no days figure: such a source sorts as the most over-stocked.
            usort($deficits, fn ($a, $b) => bccomp($a['days'], $b['days'], 10));
            usort($surpluses, fn ($a, $b) => match (true) {
                $a['days'] === $b['days'] => 0,
                $b['days'] === null => -1,
                $a['days'] === null => 1,
                default => bccomp($b['days'], $a['days'], 10),
            });

            $dest = $deficits[0]['row'];
            $src = $surpluses[0]['row'];

            $excessSrc = bcsub((string) $src->current_stock, bcmul((string) $src->avg_daily_sales, '30', 10), 10);
            $shortfallDest = bcsub(bcmul((string) $dest->avg_daily_sales, '30', 10), (string) $dest->current_stock, 10);

            // Whole numbers, rounded up; rounding to 6 decimals first drops noise (9.0000001 must not become 10).
            $want = bccomp($excessSrc, $shortfallDest, 10) < 0 ? $excessSrc : $shortfallDest;
            $qty = 0;
            if (bccomp($want, '0', 10) > 0) {
                $rounded = bcadd($want, '0.0000005', 6);
                $whole = bcadd($rounded, '0', 0);
                $qty = (int) (bccomp($rounded, $whole, 6) > 0 ? bcadd($whole, '1', 0) : $whole);
            }

            if ($qty > 0) {
                $suggestions[] = [
                    'product_id' => (int) $src->product_id,
                    'product_name' => $src->product_name,
                    'measure' => $src->measure,
                    'category_name' => $src->category_name,
                    'from_location_id' => (int) $src->location_id,
                    'from_location_name' => $src->location_name,
                    'from_days_of_cover' => $surpluses[0]['days'] !== null ? (int) bcadd($surpluses[0]['days'], '0.5', 0) : null,
                    'to_location_id' => (int) $dest->location_id,
                    'to_location_name' => $dest->location_name,
                    'to_days_of_cover' => (int) bcadd($deficits[0]['days'], '0.5', 0),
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
            ?? Location::where('type', 'store')->orderByDesc('is_active')->orderBy('id')->firstOrFail()->id; // an active store first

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
            StockLock::shared(array_column($validated['items'], 'product_id'));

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
