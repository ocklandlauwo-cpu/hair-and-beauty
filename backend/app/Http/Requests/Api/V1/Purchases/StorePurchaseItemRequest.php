<?php

namespace App\Http\Requests\Api\V1\Purchases;

class StorePurchaseItemRequest extends PurchaseCorrectionRequest
{
    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'quantity' => ['required', 'integer', 'min:1'],
            'unit_cost' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'batch_number' => ['nullable', 'string', 'max:50'],
            'expiry_date' => ['nullable', 'date'],
            ...$this->reasonRules(),
        ];
    }
}
