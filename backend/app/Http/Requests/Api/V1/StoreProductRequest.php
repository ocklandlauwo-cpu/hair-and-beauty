<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\GuardsProductPrices;
use Illuminate\Foundation\Http\FormRequest;

class StoreProductRequest extends FormRequest
{
    use GuardsProductPrices;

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
            'wholesale_threshold' => ['nullable', 'integer', 'min:1'],
            'wholesale_price' => ['required', 'numeric', 'min:0'],
            'retail_price' => ['required', 'numeric', 'min:0'],
            'image_path' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
