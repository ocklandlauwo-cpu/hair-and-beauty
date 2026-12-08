<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\Product;
use App\Support\Subscription\Entitlements;
use Closure;
use Illuminate\Validation\Rule;

/** Rules for products.measure and the wholesale threshold that depends on it. */
trait ValidatesProductMeasure
{
    /** The product being updated, null when creating. */
    abstract protected function boundProduct(): ?Product;

    /** @return array<int, mixed> */
    protected function measureRules(): array
    {
        return [
            'sometimes',
            Rule::in(Product::MEASURES),
            function (string $attribute, mixed $value, Closure $fail): void {
                if ($value === 'piece' || $value === $this->boundProduct()?->measure) {
                    return;
                }
                if (! Entitlements::forUser($this->user())?->hasModule('measured_products')) {
                    $fail('Products sold by measure are not switched on for this business.');
                }
            },
        ];
    }

    /** @return array<int, mixed> */
    protected function thresholdRules(): array
    {
        return [
            'nullable', 'numeric', 'gt:0',
            function (string $attribute, mixed $value, Closure $fail): void {
                if ($value === null || ! is_numeric($value)) {
                    return;
                }
                if (round((float) $value, 3) != (float) $value) {
                    $fail('The wholesale threshold may have at most 3 decimals.');

                    return;
                }
                $measure = $this->input('measure') ?? $this->boundProduct()?->measure ?? 'piece';
                if ($measure === 'piece' && floor((float) $value) != (float) $value) {
                    $fail('The wholesale threshold must be a whole number for products sold by the piece.');
                }
            },
        ];
    }
}
