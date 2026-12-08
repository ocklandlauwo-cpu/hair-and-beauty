<?php

namespace App\Http\Requests\Api\V1\Purchases;

use App\Rules\Quantity;
class UpdatePurchaseItemRequest extends PurchaseCorrectionRequest
{
    public function rules(): array
    {
        return [
            'quantity' => ['nullable', 'bail', 'numeric', new Quantity($this->lineMeasure(...)), 'required_without:unit_cost'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99', 'required_without:quantity'],
            ...$this->reasonRules(),
            ...$this->allocationRules('allocations'),
        ];
    }
}
