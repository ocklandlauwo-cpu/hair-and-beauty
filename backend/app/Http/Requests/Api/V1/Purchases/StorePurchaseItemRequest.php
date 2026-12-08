<?php

namespace App\Http\Requests\Api\V1\Purchases;

use App\Rules\Quantity;
use App\Http\Requests\Api\V1\Concerns\IgnoresExpiryWithoutModule;

class StorePurchaseItemRequest extends PurchaseCorrectionRequest
{
    use IgnoresExpiryWithoutModule;

    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'quantity' => ['required', 'bail', 'numeric', new Quantity(Quantity::forItems())],
            'unit_cost' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'batch_number' => ['nullable', 'string', 'max:50'],
            'expiry_date' => ['nullable', 'date'],
            ...$this->reasonRules(),
        ];
    }
}
