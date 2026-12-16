<?php

namespace App\Http\Requests\Api\V1\Purchases;

use App\Models\Batch;
use App\Rules\Quantity;
use Illuminate\Contracts\Validation\Validator;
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
            // An existing batch of this product (checked below), or a new one from batch_number / expiry_date.
            'batch_id' => ['nullable', 'integer', 'exists:batches,id'],
            'batch_number' => ['nullable', 'string', 'max:50'],
            'expiry_date' => ['nullable', 'date'],
            ...$this->reasonRules(),
        ];
    }

    /** A given batch_id must be a batch of the product (as for a normal purchase). */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || $this->input('batch_id') === null) {
                return;
            }
            if ((int) Batch::whereKey((int) $this->input('batch_id'))->value('product_id') !== (int) $this->input('product_id')) {
                $validator->errors()->add('batch_id', 'The batch does not belong to this product.');
            }
        });
    }
}
