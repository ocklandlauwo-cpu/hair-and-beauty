<?php

namespace App\Services\Purchases;

use App\Models\Batch;
use App\Models\Distribution;
use App\Models\Location;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseAdjustment;
use App\Models\PurchaseItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Rules\Quantity;
use App\Support\StockLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Corrects a purchase after the fact: edit a line's quantity or unit cost, add a line, delete a
 * line, or delete the whole purchase. stock_movements is never changed; every stock change is a
 * new purchase_correction row (an added line is a normal 'purchase' row, as at purchase time).
 *
 * Reductions take from the purchase's store first, up to its current stock of the product; the
 * rest must come from shops the admin names in $allocations ([{location_id, quantity}]), each at
 * most that shop's stock, adding up exactly to the remainder. If the store and all shops together
 * hold less than the amount to remove (it has been sold), the correction is refused.
 *
 * Every operation runs in one transaction that locks the purchase row (FOR UPDATE) and takes a
 * transaction-level advisory lock per product before reading stock, so two corrections cannot
 * both spend the same stock. Products are locked in ascending id order to avoid deadlocks.
 */
class PurchaseCorrection
{
    public const WINDOW_DAYS = 30;

    public const TIMEZONE = 'Africa/Dar_es_Salaam';

    public const MOVEMENT_TYPE = 'purchase_correction';

    /**
     * Quantities are numeric strings of scale 3 ("2.500"); compared with bccomp and summed with bcadd.
     *
     * What a removal of $remove units of this line's product would take, without changing anything.
     */
    public function availability(PurchaseItem $item, string $remove): array
    {
        $purchase = Purchase::findOrFail($item->purchase_id);
        $store = $this->storeFor($purchase);

        return $this->availabilityFor($store, $item->product_id, Quantity::normalize($remove));
    }

    public function editLine(PurchaseItem $item, ?string $quantity, ?string $unitCost, string $reason, array $allocations, User $user): PurchaseItem
    {
        return DB::transaction(function () use ($item, $quantity, $unitCost, $reason, $allocations, $user) {
            $purchase = $this->lockPurchase($item->purchase_id);
            $this->lockProducts([$item->product_id]);
            $line = $this->lockLine($purchase, $item->id);

            $old = ['quantity' => $line->quantity, 'unit_cost' => $line->unit_cost];
            $newQuantity = $quantity !== null ? Quantity::normalize($quantity) : $line->quantity;
            $delta = bcsub($newQuantity, $line->quantity, 3);
            $store = $this->storeFor($purchase);
            $record = null;

            if (bccomp($delta, '0', 3) < 0) {
                $removal = bcmul($delta, '-1', 3);
                $plan = $this->plan($store, $line->product_id, $removal, $allocations);
                $this->writeRemoval($purchase, $line->product_id, [[$line->batch_id, $line->unit_cost, $removal]], $plan, $reason, $user);
                $record = $plan;
            } elseif ($allocations !== []) {
                throw PurchaseCorrectionException::allocationMismatch(
                    'Allocations are only accepted when stock is removed.',
                    ['product_id' => $line->product_id, 'required' => '0.000', 'allocated' => $this->allocatedTotal($allocations)],
                );
            }

            $line->forceFill(['quantity' => $newQuantity, 'unit_cost' => $unitCost ?? $line->unit_cost])->save();
            $line->refresh();

            if (bccomp($delta, '0', 3) > 0) {
                $this->writeMovement($purchase, $line->product_id, $store->id, $delta, $line->batch_id, $line->unit_cost, $reason, $user);
                // The audit says where the extra stock went (the store), as a removal says where it came from.
                $record = ['store' => ['location_id' => $store->id, 'quantity' => $delta], 'shops' => [], 'added' => true];
            }

            $this->audit($purchase, $line->id, 'edit_line', $old, ['quantity' => $line->quantity, 'unit_cost' => $line->unit_cost], $record, $reason, $user);
            $this->recomputeLatestCost($line->product_id);

            return $line;
        });
    }

    /** @param array{product_id:int, quantity:string|int|float, unit_cost:string|int|float, batch_id?:?int, batch_number?:?string, expiry_date?:?string} $data */
    public function addLine(Purchase $purchase, array $data, string $reason, User $user): PurchaseItem
    {
        return DB::transaction(function () use ($purchase, $data, $reason, $user) {
            $purchase = $this->lockPurchase($purchase->id);
            $productId = (int) $data['product_id'];
            $this->lockProducts([$productId]);
            if (! Product::whereKey($productId)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['product_id' => 'This product is inactive. Activate it before adding it to a purchase.']);
            }

            // An existing batch of the product (validated by the request), else as PurchaseController@store:
            // a batch is created when an expiry date or batch number is given.
            $batchId = isset($data['batch_id']) ? (int) $data['batch_id'] : null;
            if ($batchId === null && (! empty($data['expiry_date']) || ! empty($data['batch_number']))) {
                $batchId = Batch::create([
                    'product_id' => $productId,
                    'batch_number' => $data['batch_number'] ?? null,
                    'expiry_date' => $data['expiry_date'] ?? null,
                ])->id;
            }

            $line = PurchaseItem::create([
                'purchase_id' => $purchase->id,
                'product_id' => $productId,
                'batch_id' => $batchId,
                'quantity' => Quantity::normalize($data['quantity']),
                'unit_cost' => $data['unit_cost'],
            ]);
            // ↑ trg_update_latest_cost sets latest_cost to this line's cost; recomputed below.
            $line->refresh();

            StockMovement::create([
                'product_id' => $productId,
                'location_id' => $this->storeFor($purchase)->id,
                'movement_type' => 'purchase',
                'quantity' => $line->quantity,
                'reference_type' => 'purchase',
                'reference_id' => $purchase->id,
                'batch_id' => $batchId,
                'unit_cost' => $line->unit_cost,
                'performed_by' => $user->id,
            ]);

            $this->audit($purchase, $line->id, 'add_line', null, $this->lineSnapshot($line), null, $reason, $user);
            $this->recomputeLatestCost($productId);

            return $line;
        });
    }

    public function deleteLine(PurchaseItem $item, string $reason, array $allocations, User $user): void
    {
        DB::transaction(function () use ($item, $reason, $allocations, $user) {
            $purchase = $this->lockPurchase($item->purchase_id);
            $this->lockProducts([$item->product_id]);
            $line = $this->lockLine($purchase, $item->id);

            $plan = $this->plan($this->storeFor($purchase), $line->product_id, $line->quantity, $allocations);
            $this->writeRemoval($purchase, $line->product_id, [[$line->batch_id, $line->unit_cost, $line->quantity]], $plan, $reason, $user);

            $old = $this->lineSnapshot($line);
            $line->delete();

            $this->audit($purchase, $line->id, 'delete_line', $old, null, $plan, $reason, $user);
            $this->recomputeLatestCost($line->product_id);
        });
    }

    /** @param array<int|string, array<int, array{location_id:int, quantity:string}>> $allocationsByProduct keyed by product_id */
    public function deletePurchase(Purchase $purchase, string $reason, array $allocationsByProduct, User $user): void
    {
        DB::transaction(function () use ($purchase, $reason, $allocationsByProduct, $user) {
            $purchase = $this->lockPurchase($purchase->id);
            $lines = PurchaseItem::where('purchase_id', $purchase->id)->orderBy('id')->lockForUpdate()->get();
            $byProduct = $lines->groupBy('product_id')->sortKeys();
            $this->lockProducts($byProduct->keys()->all());

            $unknown = array_diff(array_map('intval', array_keys($allocationsByProduct)), $byProduct->keys()->map(fn ($k) => (int) $k)->all());
            if ($unknown !== []) {
                throw PurchaseCorrectionException::allocationMismatch(
                    'Allocations name a product that is not on this purchase.',
                    ['product_id' => (int) reset($unknown), 'reason' => 'product_not_on_purchase'],
                );
            }

            $store = $this->storeFor($purchase);

            // Validate every product before writing anything (the transaction also rolls back on failure).
            $plans = [];
            foreach ($byProduct as $productId => $productLines) {
                $plans[$productId] = $this->plan($store, (int) $productId, $productLines->reduce(fn (string $sum, PurchaseItem $l) => bcadd($sum, $l->quantity, 3), '0.000'), $allocationsByProduct[$productId] ?? []);
            }

            $record = [];
            foreach ($byProduct as $productId => $productLines) {
                $chunks = $productLines->map(fn (PurchaseItem $l) => [$l->batch_id, $l->unit_cost, $l->quantity])->all();
                $this->writeRemoval($purchase, (int) $productId, $chunks, $plans[$productId], $reason, $user);
                $record[(string) $productId] = $plans[$productId];
            }

            $old = array_merge(
                $purchase->only(['supplier_name', 'invoice_number', 'notes']),
                ['purchase_date' => $purchase->purchase_date?->toDateString()],
                ['items' => $lines->map(fn ($l) => $this->lineSnapshot($l))->all()],
            );

            $purchase->forceFill(['deleted_at' => now(), 'deleted_by' => $user->id, 'delete_reason' => $reason])->save();

            $this->audit($purchase, null, 'delete_purchase', $old, null, $record === [] ? null : $record, $reason, $user);

            foreach ($byProduct->keys() as $productId) {
                $this->recomputeLatestCost((int) $productId);
            }
        });
    }

    /** Whether the purchase date is within the correction window: purchase_date >= today (EAT) − 30 days. */
    public static function withinWindow(Purchase $purchase): bool
    {
        $earliest = Carbon::now(self::TIMEZONE)->startOfDay()->subDays(self::WINDOW_DAYS)->toDateString();

        return $purchase->purchase_date !== null && $purchase->purchase_date->toDateString() >= $earliest;
    }

    // ── Locking ─────────────────────────────────────────────────────────────

    private function lockPurchase(int $purchaseId): Purchase
    {
        $purchase = Purchase::whereKey($purchaseId)->lockForUpdate()->first();

        if ($purchase === null || $purchase->deleted_at !== null) {
            throw (new ModelNotFoundException)->setModel(Purchase::class, [$purchaseId]);
        }
        if (! self::withinWindow($purchase)) {
            throw PurchaseCorrectionException::windowClosed();
        }

        // A purchase received into a shop waits in a pending distribution; its stock is in
        // neither the store nor the shop until the seller confirms (or someone cancels it).
        $pending = Distribution::where('purchase_id', $purchase->id)->where('status', 'pending')->lockForUpdate()->value('id');
        if ($pending !== null) {
            throw PurchaseCorrectionException::distributionPending((int) $pending);
        }

        return $purchase;
    }

    /** @param array<int|string> $productIds */
    private function lockProducts(array $productIds): void
    {
        StockLock::exclusive($productIds);
    }

    private function lockLine(Purchase $purchase, int $itemId): PurchaseItem
    {
        return PurchaseItem::whereKey($itemId)->where('purchase_id', $purchase->id)->lockForUpdate()->firstOrFail();
    }

    // ── Stock ───────────────────────────────────────────────────────────────

    /**
     * The location the purchase was received at: where its 'purchase' movements went (rows written by
     * PurchaseController@store reference the purchase; rows from the MySQL import reference the line).
     * Falls back to the business's store, as PurchaseController@store chooses it.
     */
    private function storeFor(Purchase $purchase): Location
    {
        $locationId = StockMovement::query()
            ->where('movement_type', 'purchase')
            ->where(function ($q) use ($purchase) {
                $q->where(fn ($q) => $q->where('reference_type', 'purchase')->where('reference_id', $purchase->id))
                    ->orWhere(fn ($q) => $q->where('reference_type', PurchaseItem::class)
                        ->whereIn('reference_id', PurchaseItem::where('purchase_id', $purchase->id)->select('id')));
            })
            ->orderBy('id')
            ->value('location_id');

        return ($locationId !== null ? Location::find($locationId) : null)
            ?? Location::where('type', 'store')->orderBy('id')->firstOrFail();
    }

    /** @return array<int, string> current stock of the product per location_id (scale 3), all batches */
    private function stockByLocation(int $productId): array
    {
        return StockMovement::query()
            ->where('product_id', $productId)
            ->groupBy('location_id')
            ->selectRaw('location_id, SUM(quantity) AS stock')
            ->pluck('stock', 'location_id')
            ->mapWithKeys(fn ($stock, $locationId) => [(int) $locationId => bcadd((string) $stock, '0', 3)])
            ->all();
    }

    /** A stock figure with negatives shown as zero. */
    private function floorZero(?string $stock): string
    {
        return $stock !== null && bccomp($stock, '0', 3) > 0 ? $stock : '0.000';
    }

    private function availabilityFor(Location $store, int $productId, string $remove): array
    {
        $stock = $this->stockByLocation($productId);
        $storeStock = $this->floorZero($stock[$store->id] ?? null);

        // Only active shops: stock in a switched-off shop cannot be taken back.
        $shops = Location::where('type', 'shop')->where('is_active', true)->whereKeyNot($store->id)->orderBy('name')->get(['id', 'name'])
            ->map(fn (Location $l) => ['location_id' => $l->id, 'name' => $l->name, 'stock' => $this->floorZero($stock[$l->id] ?? null)])
            ->filter(fn ($s) => bccomp($s['stock'], '0', 3) > 0)
            ->values()
            ->all();

        return [
            'store' => ['location_id' => $store->id, 'name' => $store->name, 'stock' => $storeStock],
            'shops' => $shops,
            'removable' => array_reduce(array_column($shops, 'stock'), fn (string $sum, string $s) => bcadd($sum, $s, 3), $storeStock),
            'required' => $remove,
            'needs_allocation' => bccomp($remove, $storeStock, 3) > 0,
        ];
    }

    /**
     * Validate a removal of $remove units and decide where it comes from.
     *
     * @return array{store: array{location_id:int, quantity:string}, shops: array<int, array{location_id:int, quantity:string}>}
     */
    private function plan(Location $store, int $productId, string $remove, array $allocations): array
    {
        $a = $this->availabilityFor($store, $productId, $remove);

        if (bccomp($a['removable'], $remove, 3) < 0) {
            throw PurchaseCorrectionException::insufficientStock($a['removable'], $remove, $productId);
        }

        $fromStore = bccomp($remove, $a['store']['stock'], 3) < 0 ? $remove : $a['store']['stock'];
        $remainder = bcsub($remove, $fromStore, 3);
        $shopStock = array_column($a['shops'], 'stock', 'location_id');

        $shops = [];
        foreach ($allocations as $allocation) {
            $locationId = (int) ($allocation['location_id'] ?? 0);
            $quantity = Quantity::normalize($allocation['quantity'] ?? 0);
            $details = ['product_id' => $productId, 'location_id' => $locationId];

            if (bccomp($quantity, '0', 3) <= 0) {
                throw PurchaseCorrectionException::allocationMismatch('Each allocation must take more than zero.', $details + ['reason' => 'invalid_quantity']);
            }
            if (isset($shops[$locationId])) {
                throw PurchaseCorrectionException::allocationMismatch('A shop appears more than once in the allocations.', $details + ['reason' => 'duplicate_location']);
            }
            if ($locationId === $store->id || Location::whereKey($locationId)->where('type', 'store')->exists()) {
                throw PurchaseCorrectionException::allocationMismatch('Allocations can only name shops; the store is used first automatically.', $details + ['reason' => 'store_not_allowed']);
            }
            if (! Location::whereKey($locationId)->where('type', 'shop')->exists()) {
                throw PurchaseCorrectionException::allocationMismatch('Allocations can only name shops of this business.', $details + ['reason' => 'unknown_location']);
            }
            if (! Location::whereKey($locationId)->where('is_active', true)->exists()) {
                throw PurchaseCorrectionException::allocationMismatch('Allocations can only name active shops.', $details + ['reason' => 'inactive_location']);
            }
            $available = $shopStock[$locationId] ?? '0.000';
            if (bccomp($quantity, $available, 3) > 0) {
                throw PurchaseCorrectionException::allocationMismatch('An allocation is more than the shop has in stock.', $details + ['reason' => 'over_stock', 'stock' => $available, 'quantity' => $quantity]);
            }

            $shops[$locationId] = ['location_id' => $locationId, 'quantity' => $quantity];
        }

        $allocated = $this->allocatedTotal($shops);
        if (bccomp($allocated, $remainder, 3) !== 0) {
            throw PurchaseCorrectionException::allocationMismatch(
                bccomp($remainder, '0', 3) === 0
                    ? 'The store holds enough stock; no shop allocations are needed.'
                    : 'The store holds '.Quantity::display($fromStore).' of the '.Quantity::display($remove).' units; the shop allocations must add up to '.Quantity::display($remainder).'.',
                ['product_id' => $productId, 'reason' => 'total_mismatch', 'required' => $remainder, 'allocated' => $allocated],
            );
        }

        return ['store' => ['location_id' => $store->id, 'quantity' => $fromStore], 'shops' => array_values($shops)];
    }

    /**
     * Write the negative correction rows for a plan. $lines are [batch_id, unit_cost, quantity] chunks
     * adding up to the plan's total; sources (store, then each shop) are spent across them in order,
     * so each row carries the batch and cost of the line it reverses.
     */
    private function writeRemoval(Purchase $purchase, int $productId, array $lines, array $plan, string $reason, User $user): void
    {
        $sources = array_filter([$plan['store'], ...$plan['shops']], fn ($s) => bccomp($s['quantity'], '0', 3) > 0);
        $sources = array_values($sources);
        $s = 0;

        foreach ($lines as [$batchId, $unitCost, $quantity]) {
            $left = Quantity::normalize($quantity);
            while (bccomp($left, '0', 3) > 0 && isset($sources[$s])) {
                $take = bccomp($left, $sources[$s]['quantity'], 3) < 0 ? $left : $sources[$s]['quantity'];
                $this->writeMovement($purchase, $productId, $sources[$s]['location_id'], bcmul($take, '-1', 3), $batchId, $unitCost, $reason, $user);
                $left = bcsub($left, $take, 3);
                $sources[$s]['quantity'] = bcsub($sources[$s]['quantity'], $take, 3);
                if (bccomp($sources[$s]['quantity'], '0', 3) === 0) {
                    $s++;
                }
            }
        }
    }

    private function writeMovement(Purchase $purchase, int $productId, int $locationId, string $quantity, ?int $batchId, string $unitCost, string $reason, User $user): void
    {
        StockMovement::create([
            'product_id' => $productId,
            'location_id' => $locationId,
            'movement_type' => self::MOVEMENT_TYPE,
            'quantity' => $quantity,
            'reference_type' => 'purchase',
            'reference_id' => $purchase->id,
            'batch_id' => $batchId,
            'unit_cost' => $unitCost,
            'performed_by' => $user->id,
            'notes' => $reason,
        ]);
    }

    // ── Cost and audit ──────────────────────────────────────────────────────

    /**
     * latest_cost follows the most recent remaining line of a non-deleted purchase (purchase_date
     * desc, then line id desc). With no line left it is kept as it is.
     */
    private function recomputeLatestCost(int $productId): void
    {
        $cost = DB::table('purchase_items')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->whereNull('purchases.deleted_at')
            ->where('purchase_items.product_id', $productId)
            ->orderByDesc('purchases.purchase_date')
            ->orderByDesc('purchase_items.id')
            ->value('purchase_items.unit_cost');

        if ($cost !== null) {
            Product::whereKey($productId)->update(['latest_cost' => $cost]);
        }
    }

    private function audit(Purchase $purchase, ?int $itemId, string $action, ?array $old, ?array $new, ?array $allocations, string $reason, User $user): void
    {
        PurchaseAdjustment::create([
            'purchase_id' => $purchase->id,
            'purchase_item_id' => $itemId,
            'action' => $action,
            'old' => $old,
            'new' => $new,
            'allocations' => $allocations,
            'reason' => $reason,
            'performed_by' => $user->id,
        ]);
    }

    private function lineSnapshot(PurchaseItem $line): array
    {
        return [
            'id' => $line->id,
            'product_id' => $line->product_id,
            'batch_id' => $line->batch_id,
            'quantity' => $line->quantity,
            'unit_cost' => $line->unit_cost,
        ];
    }

    private function allocatedTotal(array $allocations): string
    {
        return array_reduce($allocations, fn (string $sum, $a) => bcadd($sum, Quantity::normalize($a['quantity'] ?? 0), 3), '0.000');
    }
}
