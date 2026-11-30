<?php

namespace App\Http\Requests\Api\V1\Purchases;

/** allocations: {product_id: [{location_id, quantity}]} */
class DeletePurchaseRequest extends PurchaseCorrectionRequest
{
    public function rules(): array
    {
        return [
            ...$this->reasonRules(),
            'allocations' => ['nullable', 'array'],
            ...$this->allocationRules('allocations.*'),
        ];
    }
}
