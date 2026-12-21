<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RevertSaleRequest;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Support\StockLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class RevertSaleController extends Controller
{
    public function __invoke(RevertSaleRequest $request, Sale $sale): JsonResponse
    {
        $this->authorize('revert', $sale);
        // A sale made by completing a customer order belongs to that order (its payments are the money in).
        if ($sale->customer_order_id !== null) {
            return response()->json(['message' => "This sale completes customer order #{$sale->customer_order_id}, so it cannot be reverted here."], 422);
        }

        $user = $request->user();

        DB::transaction(function () use ($sale, $user, $request) {
            // Stationery: the materials the sale's service lines took.
            $materialsUsed = StockMovement::where('reference_type', 'sale_service')
                ->whereIn('reference_id', $sale->serviceLines()->select('id'))
                ->where('movement_type', 'service_use')
                ->get();
            StockLock::shared([...$sale->items()->pluck('product_id')->all(), ...$materialsUsed->pluck('product_id')->all()]);
            $sale->update([
                'is_reverted' => true,
                'reverted_by' => $user->id,
                'reverted_at' => now(),
                'revert_reason' => $request->validated()['reason'],
            ]);

            // Give back only what this sale took out: a history-only sale (e.g. imported by
            // sales:import-legacy) wrote no stock movement, so its revert writes none either.
            $tookStock = StockMovement::where('reference_type', 'sale')->where('reference_id', $sale->id)
                ->where('movement_type', 'sale')->exists();
            foreach ($tookStock ? $sale->items : [] as $saleItem) {
                StockMovement::create([
                    'product_id' => $saleItem->product_id,
                    'location_id' => $sale->location_id,
                    'movement_type' => 'sale_revert',
                    'quantity' => $saleItem->quantity,
                    'reference_type' => 'sale',
                    'reference_id' => $sale->id,
                    'batch_id' => $saleItem->batch_id,
                    'unit_cost' => $saleItem->unit_cost,
                    'performed_by' => $user->id,
                ]);
            }
            foreach ($materialsUsed as $used) {
                StockMovement::create([
                    'product_id' => $used->product_id,
                    'location_id' => $used->location_id,
                    'movement_type' => 'service_use_revert',
                    'quantity' => bcmul((string) $used->quantity, '-1', 3),
                    'reference_type' => 'sale_service',
                    'reference_id' => $used->reference_id,
                    'unit_cost' => $used->unit_cost,
                    'performed_by' => $user->id,
                ]);
            }
        });

        return response()->json(['data' => $sale->fresh()->only([
            'id', 'is_reverted', 'reverted_by', 'reverted_at', 'revert_reason',
        ])]);
    }
}
