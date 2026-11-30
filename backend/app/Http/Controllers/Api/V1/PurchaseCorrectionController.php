<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Purchases\DeletePurchaseItemRequest;
use App\Http\Requests\Api\V1\Purchases\DeletePurchaseRequest;
use App\Http\Requests\Api\V1\Purchases\StorePurchaseItemRequest;
use App\Http\Requests\Api\V1\Purchases\UpdatePurchaseItemRequest;
use App\Models\Purchase;
use App\Models\PurchaseAdjustment;
use App\Models\PurchaseItem;
use App\Services\Purchases\PurchaseCorrection;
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
            isset($v['quantity']) ? (int) $v['quantity'] : null,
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
        abort_unless($request->user()->role === 'admin', 403);
        $purchase = Purchase::findOrFail($purchase);

        $rows = PurchaseAdjustment::with('performedBy:id,name')
            ->where('purchase_id', $purchase->id)
            ->orderBy('id')
            ->get()
            ->map(fn (PurchaseAdjustment $a) => [
                'id' => $a->id,
                'purchase_item_id' => $a->purchase_item_id,
                'action' => $a->action,
                'old' => $a->old,
                'new' => $a->new,
                'allocations' => $a->allocations,
                'reason' => $a->reason,
                'performed_by' => $a->performed_by,
                'performed_by_name' => $a->performedBy?->name,
                'created_at' => $a->created_at,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function availability(Request $request, int $purchase, int $item): JsonResponse
    {
        abort_unless($request->user()->role === 'admin', 403);
        $request->validate(['remove' => ['required', 'integer', 'min:1']]);

        return response()->json(['data' => $this->corrections->availability($this->line($purchase, $item), $request->integer('remove'))]);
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
        $line->loadMissing('product:id,name');

        return [
            'id' => $line->id,
            'purchase_id' => $line->purchase_id,
            'product_id' => $line->product_id,
            'product_name' => $line->product?->name ?? '—',
            'batch_id' => $line->batch_id,
            'quantity' => $line->quantity,
            'unit_cost' => $line->unit_cost,
            'line_total' => $line->quantity * (float) $line->unit_cost,
        ];
    }
}
