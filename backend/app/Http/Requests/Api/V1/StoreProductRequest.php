<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\GuardsProductPrices;
use App\Http\Requests\Api\V1\Concerns\ValidatesProductMeasure;
use App\Http\Requests\Api\V1\Concerns\ValidatesStationeryProduct;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreProductRequest extends FormRequest
{
    use GuardsProductPrices;
    use ValidatesProductMeasure;
    use ValidatesStationeryProduct;

    /** A new product always gets prices (required below): products.set_prices is always needed. */
    public function authorize(): bool
    {
        return $this->authorizeProductWrite(true);
    }

    public function rules(): array
    {
        return [
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'name' => ['required', 'string', 'max:200'],
            'sku' => ['nullable', 'string', 'max:50', 'unique:products,sku'],
            'unit' => ['nullable', 'string', 'max:20'],
            'measure' => $this->measureRules(),
            'wholesale_threshold' => $this->thresholdRules(),
            'wholesale_price' => ['required', 'numeric', 'min:0'],
            'retail_price' => ['required', 'numeric', 'min:0'],
            'image_path' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ] + $this->stationeryRules();
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $v) => $this->validateStationeryProduct($v));
    }

    protected function boundProduct(): ?Product
    {
        return null;
    }
}
