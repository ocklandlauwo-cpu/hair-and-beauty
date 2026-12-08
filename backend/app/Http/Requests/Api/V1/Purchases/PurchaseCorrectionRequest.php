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

    /** @var array<int, array{measure: string, name: string}>|null every needed product's measure, loaded once per request */
    private ?array $measures = null;

    /**
     * Measure of the product an allocation row belongs to: the key of
     * allocations.{productId}.N.quantity (delete purchase), else the product of the route's line.
     * One query per request, however many allocation rows there are.
     *
     * @return array{measure: string, name: string}|string
     */
    public function lineMeasure(string $attribute): array|string
    {
        $parts = explode('.', $attribute);
        $byProductKey = count($parts) === 4;

        $this->measures ??= $byProductKey
            ? Quantity::productInfo(array_keys((array) $this->input('allocations', [])))
            : DB::table('purchase_items')
                ->join('products', 'products.id', '=', 'purchase_items.product_id')
                ->where('purchase_items.id', (int) $this->route('item'))
                ->get(['products.id', 'products.measure', 'products.name'])
                ->mapWithKeys(fn ($p) => [(int) $p->id => ['measure' => $p->measure, 'name' => $p->name]])
                ->all();

        return $byProductKey
            ? ($this->measures[(int) $parts[1]] ?? 'piece')
            : (reset($this->measures) ?: 'piece');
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
