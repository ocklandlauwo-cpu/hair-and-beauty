<?php

namespace App\Http\Requests\Api\V1\Purchases;

class DeletePurchaseItemRequest extends PurchaseCorrectionRequest
{
    public function rules(): array
    {
        return [
            ...$this->reasonRules(),
            ...$this->allocationRules('allocations'),
        ];
    }
}
