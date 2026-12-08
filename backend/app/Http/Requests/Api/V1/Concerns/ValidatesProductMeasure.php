<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\Product;
use App\Rules\Quantity;
use App\Support\Subscription\Entitlements;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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
            'nullable', 'bail', 'numeric', 'gt:0',
            new Quantity(fn () => $this->input('measure') ?? $this->boundProduct()?->measure ?? 'piece'),
        ];
    }

    /**
     * Switching to piece while the STORED threshold has decimals (and no threshold is sent
     * along) would leave a piece product with a fractional threshold.
     */
    protected function refuseFractionalStoredThreshold(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $product = $this->boundProduct();
            if ($product === null || $this->input('measure') !== 'piece' || $this->exists('wholesale_threshold')) {
                return;
            }
            if ($product->wholesale_threshold !== null && ! Quantity::isWhole($product->wholesale_threshold)) {
                $validator->errors()->add('wholesale_threshold', 'Pieces need a whole wholesale threshold.');
            }
        });
    }
}
