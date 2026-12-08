<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Purchases\DeletePurchaseItemRequest;
use App\Http\Requests\Api\V1\Purchases\DeletePurchaseRequest;
use App\Http\Requests\Api\V1\Purchases\StorePurchaseItemRequest;
use App\Http\Requests\Api\V1\Purchases\UpdatePurchaseItemRequest;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseAdjustment;
use App\Models\PurchaseItem;
use App\Rules\Quantity;
use App\Services\Purchases\PurchaseCorrection;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin corrections to a recorded purchase. Route ids are resolved here, after the admin check,
 * rather than by implicit binding: a seller cannot see purchases under RLS and would otherwise get
 * 404 instead of 403. A deleted purchase, or another business's, is 404.
 */
class PurchaseCorrectionController extends Controller
{
    public function __construct(private readonly PurchaseCorrection $corrections) {}

    public function update(UpdatePurchaseItemRequest $request, int $purchase, int $item): JsonResponse
    {
        $line = $this->line($purchase, $item);
        $v = $request->validated();

        $line = $this->corrections->editLine(
            $line,
            isset($v['quantity']) ? Quantity::normalize($v['quantity']) : null,
            isset($v['unit_cost']) ? (string) $v['unit_cost'] : null,
            $v['reason'],
            $v['allocations'] ?? [],
            $request->user(),
        );

        return response()->json(['data' => $this->itemData($line)]);
    }

    public function store(StorePurchaseItemRequest $request, int $purchase): JsonResponse
    {
        $v = $request->validated();
        $line = $this->corrections->addLine($this->purchase($purchase), $v, $v['reason'], $request->user());

        return response()->json(['data' => $this->itemData($line)], 201);
    }

    public function destroyItem(DeletePurchaseItemRequest $request, int $purchase, int $item): JsonResponse
    {
        $v = $request->validated();
        $this->corrections->deleteLine($this->line($purchase, $item), $v['reason'], $v['allocations'] ?? [], $request->user());

        return response()->json(['message' => 'Purchase line deleted.']);
    }

    public function destroy(DeletePurchaseRequest $request, int $purchase): JsonResponse
    {
        $v = $request->validated();
        $this->corrections->deletePurchase($this->purchase($purchase), $v['reason'], $v['allocations'] ?? [], $request->user());

        return response()->json(['message' => 'Purchase deleted.']);
    }

    /** The correction history of a purchase, oldest first. A deleted purchase's history stays readable. */
    public function adjustments(Request $request, int $purchase): JsonResponse
    {
        abort_unless($request->user()->hasPermission('purchases.correct'), 403);
        $purchase = Purchase::findOrFail($purchase);

        $adjustments = PurchaseAdjustment::with('performedBy:id,name')
            ->where('purchase_id', $purchase->id)
            ->orderBy('id')
            ->get();

        // Each line's product: from the line if it still exists, else from any snapshot of it
        // (a deleted line's delete_line / delete_purchase snapshot carries its product_id).
        $itemProduct = PurchaseItem::where('purchase_id', $purchase->id)->pluck('product_id', 'id')->map(fn ($v) => (int) $v)->all();
        $productIds = [];
        foreach ($adjustments as $a) {
            $snapshots = array_merge([$a->old ?? [], $a->new ?? []], $a->old['items'] ?? []);
            foreach ($snapshots as $s) {
                if (isset($s['product_id'])) {
                    $productIds[] = (int) $s['product_id'];
                    if (isset($s['id'])) {
                        $itemProduct[(int) $s['id']] ??= (int) $s['product_id'];
                    }
                }
            }
            if ($a->action === 'delete_purchase' && is_array($a->allocations)) {
                array_push($productIds, ...array_map('intval', array_keys($a->allocations)));
            }
        }

        $rows = $adjustments->map(function (PurchaseAdjustment $a) use ($itemProduct, &$productIds) {
            $productId = $a->purchase_item_id !== null ? ($itemProduct[$a->purchase_item_id] ?? null) : null;
            if ($productId !== null) {
                $productIds[] = $productId;
            }

            return [
                'id' => $a->id,
                'purchase_item_id' => $a->purchase_item_id,
                'product_id' => $productId,
                'action' => $a->action,
                'old' => $a->old,
                'new' => $a->new,
                'allocations' => $a->allocations,
                'reason' => $a->reason,
                'performed_by' => $a->performed_by,
                'performed_by_name' => $a->performedBy?->name,
                'created_at' => $a->created_at,
            ];
        });

        $products = Product::whereIn('id', array_values(array_unique($productIds)))->get(['id', 'name', 'measure']);

        return response()->json([
            'data' => $rows,
            'products' => (object) $products->pluck('name', 'id')->all(),
            'measures' => (object) $products->pluck('measure', 'id')->all(),
        ]);
    }

    public function availability(Request $request, int $purchase, int $item): JsonResponse
    {
        abort_unless($request->user()->hasPermission('purchases.correct'), 403);
        $line = $this->line($purchase, $item);
        $info = Quantity::productInfo([$line->product_id])[$line->product_id] ?? 'piece';
        $request->validate(['remove' => ['required', 'bail', 'numeric', new Quantity(fn () => $info)]]);

        return response()->json(['data' => $this->corrections->availability($line, Quantity::normalize($request->input('remove')))]);
    }

    private function purchase(int $id): Purchase
    {
        return Purchase::notDeleted()->findOrFail($id);
    }

    private function line(int $purchaseId, int $itemId): PurchaseItem
    {
        return PurchaseItem::where('purchase_id', $this->purchase($purchaseId)->id)->findOrFail($itemId);
    }

    private function itemData(PurchaseItem $line): array
    {
        $line->loadMissing('product:id,name,measure');

        return [
            'id' => $line->id,
            'purchase_id' => $line->purchase_id,
            'product_id' => $line->product_id,
            'product_name' => $line->product?->name ?? '—',
            'measure' => $line->product?->measure ?? 'piece',
            'batch_id' => $line->batch_id,
            'quantity' => $line->quantity,
            'unit_cost' => $line->unit_cost,
            'line_total' => Money::lineTotal((string) $line->unit_cost, (string) $line->quantity),
        ];
    }
}
