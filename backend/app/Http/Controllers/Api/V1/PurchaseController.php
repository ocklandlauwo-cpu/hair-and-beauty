<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StorePurchaseRequest;
use App\Models\Batch;
use App\Models\Distribution;
use App\Models\DistributionItem;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Rules\Quantity;
use App\Support\BusinessContext;
use App\Support\Money;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseController extends Controller
{
    /** Purchases deleted by a correction are left out unless a purchases.correct holder asks for them (?include_deleted=1). */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Purchase::class);
        $includeDeleted = $request->boolean('include_deleted') && $request->user()->hasPermission('purchases.correct');

        $purchases = Purchase::with('items')
            ->when(! $includeDeleted, fn ($q) => $q->notDeleted())
            ->latest()
            ->paginate(50);

        return response()->json($purchases->through(fn ($p) => array_merge(
            $p->only(['id', 'purchased_by', 'supplier_id', 'supplier_name', 'invoice_number', 'purchase_date', 'notes', 'deleted_at', 'delete_reason']),
            ['total_amount' => $this->totalAmount($p->items)],
        )));
    }

    /** Sum of the lines' totals, each rounded half-up to 2 decimals; bcmath, no floats. */
    private function totalAmount(iterable $items): string
    {
        $total = '0.00';
        foreach ($items as $i) {
            $total = bcadd($total, Money::lineTotal((string) $i->unit_cost, (string) $i->quantity), 2);
        }

        return $total;
    }

    public function forecast(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Purchase::class);

        $request->validate([
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'months' => ['required', 'integer', 'min:2', 'max:12'],
        ]);

        $locationId = $request->integer('location_id');
        $months = $request->integer('months');

        $rows = DB::select("
            WITH avg_sales_90d AS (
                SELECT si.product_id, SUM(si.quantity)::decimal / 90 AS avg_daily
                FROM sale_items si
                JOIN sales s ON s.id = si.sale_id
                WHERE s.location_id = ? AND s.sale_date >= CURRENT_DATE - 90 AND s.is_reverted = false
                GROUP BY si.product_id
            ),
            avg_sales_last_year_month AS (
                SELECT si.product_id,
                       SUM(si.quantity)::decimal / EXTRACT(DAY FROM (date_trunc('month', CURRENT_DATE) - INTERVAL '1 year' + INTERVAL '1 month' - INTERVAL '1 day')) AS avg_daily
                FROM sale_items si
                JOIN sales s ON s.id = si.sale_id
                WHERE s.location_id = ?
                  AND s.sale_date >= date_trunc('month', CURRENT_DATE) - INTERVAL '1 year'
                  AND s.sale_date <  date_trunc('month', CURRENT_DATE) - INTERVAL '1 year' + INTERVAL '1 month'
                  AND s.is_reverted = false
                GROUP BY si.product_id
            ),
            blended_sales AS (
                SELECT
                    p.id AS product_id,
                    CASE
                        WHEN avly.avg_daily IS NOT NULL THEN (COALESCE(av90.avg_daily, 0) + avly.avg_daily) / 2
                        ELSE COALESCE(av90.avg_daily, 0)
                    END AS avg_daily
                FROM products p
                LEFT JOIN avg_sales_90d av90 ON av90.product_id = p.id
                LEFT JOIN avg_sales_last_year_month avly ON avly.product_id = p.id
            ),
            stock AS (
                SELECT product_id, current_stock FROM v_current_stock WHERE location_id = ?
            )
            SELECT
                p.id                                                                       AS product_id,
                p.name                                                                     AS product_name,
                p.measure,
                cat.name                                                                   AS category_name,
                p.latest_cost                                                              AS latest_cost,
                ROUND(COALESCE(bs.avg_daily, 0), 2)                                        AS avg_daily_sales,
                COALESCE(bs.avg_daily, 0)                                                  AS avg_daily_raw,
                COALESCE(st.current_stock, 0)                                              AS current_stock,
                CEIL(ROUND(COALESCE(bs.avg_daily, 0) * 30 * ?, 6))::integer                AS projected_need,
                CEIL(GREATEST(CEIL(ROUND(COALESCE(bs.avg_daily, 0) * 30 * ?, 6)) - COALESCE(st.current_stock, 0), 0))::integer AS suggested_purchase_qty
            FROM products p
            LEFT JOIN categories cat ON cat.id = p.category_id
            LEFT JOIN blended_sales bs ON bs.product_id = p.id
            LEFT JOIN stock st ON st.product_id = p.id
            WHERE p.is_active = true
            ORDER BY suggested_purchase_qty DESC
        ", [$locationId, $locationId, $locationId, $months, $months]);

        if (Permissions::businessType(BusinessContext::id()) === 'stationery') {
            $rows = $this->withMaterialUse($rows, $locationId, $months);
        }

        return response()->json(['data' => array_map(function ($r) {
            unset($r->avg_daily_raw);

            return $r;
        }, $rows)]);
    }

    /**
     * Stationery (P3-2): daily use is what the shop uses up, not only what it sells. Over the
     * last 90 days at the location: units sold (the blend above) + materials used by services
     * (service_use less reverts) + approved wastage (less reversals). The amount to buy covers
     * the months chosen; a product with a pack is bought in whole packs (rounded up).
     */
    private function withMaterialUse(array $rows, int $locationId, int $months): array
    {
        $use = DB::table('stock_movements')
            ->where('location_id', $locationId)
            ->where('created_at', '>=', now()->subDays(90))
            ->whereIn('movement_type', ['service_use', 'service_use_revert', 'wastage', 'wastage_revert'])
            ->groupBy('product_id')
            ->selectRaw("product_id,
                -SUM(CASE WHEN movement_type IN ('service_use', 'service_use_revert') THEN quantity ELSE 0 END) AS services,
                -SUM(CASE WHEN movement_type IN ('wastage', 'wastage_revert') THEN quantity ELSE 0 END) AS wastage")
            ->get()->keyBy('product_id');
        $packs = Product::whereIn('id', array_column($rows, 'product_id'))->whereNotNull('pack_size')->get(['id', 'pack_name', 'pack_size'])->keyBy('id');

        $out = array_map(function ($r) use ($use, $packs, $months) {
            $services = max((float) ($use[$r->product_id]->services ?? 0), 0) / 90;
            $wastage = max((float) ($use[$r->product_id]->wastage ?? 0), 0) / 90;
            $daily = (float) $r->avg_daily_raw + $services + $wastage;
            $stock = (float) $r->current_stock;
            $need = (int) ceil(round($daily * 30 * $months, 6));
            $buy = (int) max(ceil($need - $stock), 0);
            $pack = $packs[$r->product_id] ?? null;
            $packsToBuy = $pack ? (int) ceil($buy / $pack->pack_size) : null;

            $r->daily_services = number_format($services, 2, '.', '');
            $r->daily_wastage = number_format($wastage, 2, '.', '');
            $r->avg_daily_use = number_format($daily, 2, '.', '');
            $r->days_left = $daily > 0 ? (int) floor($stock / $daily) : null;
            $r->projected_need = $need;
            $r->pack_name = $pack?->pack_name;
            $r->pack_size = $pack?->pack_size;
            $r->packs_to_buy = $packsToBuy;
            // In packs, the amount bought is whole packs.
            $r->suggested_purchase_qty = $pack ? $packsToBuy * $pack->pack_size : $buy;

            return $r;
        }, $rows);
        usort($out, fn ($a, $b) => $b->suggested_purchase_qty <=> $a->suggested_purchase_qty);

        return $out;
    }

    /** A deleted purchase stays readable for purchases.correct holders only. */
    public function show(Request $request, Purchase $purchase): JsonResponse
    {
        $this->authorize('view', $purchase);
        abort_if($purchase->deleted_at !== null && ! $request->user()->hasPermission('purchases.correct'), 404);
        $purchase->load('items.product');

        return response()->json(['data' => array_merge(
            $purchase->only(['id', 'purchased_by', 'supplier_id', 'supplier_name', 'invoice_number', 'purchase_date', 'notes', 'deleted_at', 'delete_reason']),
            ['total_amount' => $this->totalAmount($purchase->items)],
            ['items' => $purchase->items->map(fn ($i) => [
                'id' => $i->id,
                'product_id' => $i->product_id,
                'product_name' => $i->product?->name ?? '—',
                'measure' => $i->product?->measure ?? 'piece',
                'batch_id' => $i->batch_id,
                'quantity' => $i->quantity,
                'unit_cost' => $i->unit_cost,
                'line_total' => Money::lineTotal((string) $i->unit_cost, (string) $i->quantity),
            ])],
        )]);
    }

    /**
     * Receives a purchase into the store or a shop (StorePurchaseRequest::receivingLocation decides
     * which, and who may). A seller has no INSERT/SELECT rights on purchases, purchase_items or
     * batches under RLS, so once the request has allowed them into their own shop the rows are
     * written in their business's context as admin; the request context is restored afterwards.
     *
     * With the distribution module, an admin's or store keeper's purchase into a shop is received
     * into the store and sent straight on as a pending distribution (linked by purchase_id) that
     * the shop's seller confirms; the stock reaches the shop only on confirmation.
     */
    public function store(StorePurchaseRequest $request): JsonResponse
    {
        $user = $request->user();
        $location = $request->receivingLocation();
        $validated = $request->validated();
        $shop = $request->deliveryShop();
        $stockLocation = $shop !== null ? $request->storeLocation() : $location;

        // A supplier from the list: it must be active, and its name is kept on the purchase.
        if (! empty($validated['supplier_id'])) {
            $supplier = Supplier::findOrFail($validated['supplier_id']);
            if (! $supplier->is_active) {
                throw ValidationException::withMessages(['supplier_id' => "{$supplier->name} is inactive. Choose another supplier."]);
            }
            $validated['supplier_name'] = $supplier->name;
        }

        $write = fn () => DB::transaction(function () use ($validated, $user, $stockLocation, $shop) {
            $purchase = Purchase::create([
                'purchased_by' => $user->id,
                'supplier_id' => $validated['supplier_id'] ?? null,
                'supplier_name' => $validated['supplier_name'] ?? null,
                'invoice_number' => $validated['invoice_number'] ?? null,
                'purchase_date' => $validated['purchase_date'],
                'notes' => $validated['notes'] ?? null,
            ]);

            $lines = [];
            foreach ($validated['items'] as $item) {
                $quantity = Quantity::normalize($item['quantity']);
                // Stationery packs: N packs at C each = N × size base units at C ÷ size each.
                if (($item['unit'] ?? null) === 'pack') {
                    $packSize = (string) Product::whereKey($item['product_id'])->value('pack_size');
                    $quantity = Quantity::normalize(bcmul($quantity, $packSize, 3));
                    $item['unit_cost'] = bcdiv((string) $item['unit_cost'], $packSize, 2);
                }
                $batchId = $item['batch_id'] ?? null;

                if ($batchId === null && (! empty($item['expiry_date']) || ! empty($item['batch_number']))) {
                    $batch = Batch::create([
                        'product_id' => $item['product_id'],
                        'batch_number' => $item['batch_number'] ?? null,
                        'expiry_date' => $item['expiry_date'] ?? null,
                    ]);
                    $batchId = $batch->id;
                }

                PurchaseItem::create([
                    'purchase_id' => $purchase->id,
                    'product_id' => $item['product_id'],
                    'batch_id' => $batchId,
                    'quantity' => $quantity,
                    'unit_cost' => $item['unit_cost'],
                ]);
                // ↑ triggers fn_update_product_latest_cost() automatically

                StockMovement::create([
                    'product_id' => $item['product_id'],
                    'location_id' => $stockLocation->id,
                    'movement_type' => 'purchase',
                    'quantity' => $quantity,
                    'reference_type' => 'purchase',
                    'reference_id' => $purchase->id,
                    'batch_id' => $batchId,
                    'unit_cost' => $item['unit_cost'],
                    'performed_by' => $user->id,
                ]);

                $lines[] = ['product_id' => $item['product_id'], 'batch_id' => $batchId, 'quantity' => $quantity];
            }

            $distribution = $shop !== null
                ? $this->sendToShop($purchase, $stockLocation->id, $shop->id, $lines, $user->id, $validated['supplier_name'] ?? null)
                : null;

            return [$purchase, $distribution];
        });

        [$purchase, $distribution] = $user->role === 'seller'
            ? BusinessContext::run((int) $user->business_id, $write)
            : $write();

        return response()->json([
            'data' => array_merge(
                $purchase->only(['id', 'purchased_by', 'supplier_id', 'supplier_name', 'invoice_number', 'purchase_date', 'notes']),
                [
                    'location_id' => $stockLocation->id,
                    'shop_location_id' => $shop?->id,
                    'pending_distribution' => $distribution !== null,
                    'distribution_id' => $distribution?->id,
                ],
            ),
        ], 201);
    }

    /**
     * The pending store → shop distribution for a purchase received into a shop, written as
     * DistributionController@store writes one (the store's distribution_out leaves at once).
     *
     * @param  list<array{product_id:int, batch_id:?int, quantity:string}>  $lines
     */
    private function sendToShop(Purchase $purchase, int $storeId, int $shopId, array $lines, int $userId, ?string $supplier): Distribution
    {
        $distribution = Distribution::create([
            'from_location_id' => $storeId,
            'to_location_id' => $shopId,
            'distributed_by' => $userId,
            'status' => 'pending',
            'distributed_at' => now(),
            'purchase_id' => $purchase->id,
            'notes' => 'Purchase #'.$purchase->id.($supplier !== null && $supplier !== '' ? ' from '.$supplier : ''),
        ]);

        foreach ($lines as $line) {
            DistributionItem::create([
                'distribution_id' => $distribution->id,
                'product_id' => $line['product_id'],
                'batch_id' => $line['batch_id'],
                'quantity_sent' => $line['quantity'],
            ]);

            StockMovement::create([
                'product_id' => $line['product_id'],
                'location_id' => $storeId,
                'movement_type' => 'distribution_out',
                'quantity' => bcmul($line['quantity'], '-1', 3),
                'reference_type' => 'distribution',
                'reference_id' => $distribution->id,
                'batch_id' => $line['batch_id'],
                'unit_cost' => 0,
                'performed_by' => $userId,
            ]);
        }

        return $distribution;
    }
}
