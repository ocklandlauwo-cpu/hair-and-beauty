<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\GuardsProductPrices;
use App\Http\Requests\Api\V1\Concerns\ValidatesProductMeasure;
use App\Http\Requests\Api\V1\Concerns\ValidatesStationeryProduct;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateProductRequest extends FormRequest
{
    use GuardsProductPrices;
    use ValidatesProductMeasure;
    use ValidatesStationeryProduct;

    /** Sending any price field also needs products.set_prices. */
    public function authorize(): bool
    {
        return $this->authorizeProductWrite($this->hasAny(self::PRICE_FIELDS));
    }

    public function rules(): array
    {
        $productId = $this->route('product')?->id;

        return [
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'name' => ['sometimes', 'string', 'max:200'],
            'sku' => ['nullable', 'string', 'max:50', "unique:products,sku,{$productId}"],
            'unit' => ['nullable', 'string', 'max:20'],
            'measure' => $this->measureRules(),
            'wholesale_threshold' => $this->thresholdRules(),
            'wholesale_price' => ['sometimes', 'numeric', 'min:0'],
            'retail_price' => ['sometimes', 'numeric', 'min:0'],
            'image_path' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ] + $this->stationeryRules();
    }

    public function withValidator(Validator $validator): void
    {
        $this->refuseFractionalStoredThreshold($validator);
        $validator->after(fn (Validator $v) => $this->validateStationeryProduct($v));
    }

    protected function boundProduct(): ?Product
    {
        return $this->route('product');
    }
}
