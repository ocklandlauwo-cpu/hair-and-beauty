<?php

namespace App\Http\Requests\Api\V1\Purchases;

use Illuminate\Foundation\Http\FormRequest;

/** Purchase corrections need purchases.correct and always carry a reason. */
abstract class PurchaseCorrectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('purchases.correct');
    }

    protected function reasonRules(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }

    /** [{location_id, quantity}] under $prefix ('allocations' or 'allocations.*'). */
    protected function allocationRules(string $prefix): array
    {
        return [
            $prefix => ['nullable', 'array'],
            "{$prefix}.*" => ['array'],
            "{$prefix}.*.location_id" => ['required', 'integer'],
            "{$prefix}.*.quantity" => ['required', 'integer', 'min:1'],
        ];
    }
}
