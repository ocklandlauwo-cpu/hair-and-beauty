<?php

namespace App\Http\Requests\Api\V1\Purchases;

use App\Rules\Quantity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/** Purchase corrections need purchases.correct and always carry a reason. */
abstract class PurchaseCorrectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('purchases.correct');
    }

    protected function reasonRules(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }

    /**
     * Measure of the product an allocation row belongs to: the key of
     * allocations.{productId}.N.quantity (delete purchase), else the product of the route's line.
     *
     * @return array{measure: string, name: string}|string
     */
    public function lineMeasure(string $attribute): array|string
    {
        $parts = explode('.', $attribute);
        $productId = count($parts) === 4
            ? (int) $parts[1]
            : (int) DB::table('purchase_items')->where('id', (int) $this->route('item'))->value('product_id');

        return Quantity::productInfo([$productId])[$productId] ?? 'piece';
    }

    /** [{location_id, quantity}] under $prefix ('allocations' or 'allocations.*'). */
    protected function allocationRules(string $prefix): array
    {
        return [
            $prefix => ['nullable', 'array'],
            "{$prefix}.*" => ['array'],
            "{$prefix}.*.location_id" => ['required', 'integer'],
            "{$prefix}.*.quantity" => ['required', 'bail', 'numeric', new Quantity($this->lineMeasure(...))],
        ];
    }
}
