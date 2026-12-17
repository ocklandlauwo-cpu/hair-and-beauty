<?php

namespace App\Http\Requests\Api\V1\Rent;

use Illuminate\Foundation\Http\FormRequest;

/** A correction of past rent terms: only the keys sent are corrected; `due_weekday: null` clears it. */
class CorrectAgreementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // rent.manage is enforced by the route's permission middleware
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
            'starts_on' => ['sometimes', 'date_format:Y-m-d'],
            'terms' => ['sometimes', 'array', 'max:50'],
            'terms.*.id' => ['required', 'integer', 'distinct'],
            'terms.*.amount' => ['sometimes', 'numeric', 'gt:0', 'max:9999999999999999', 'decimal:0,2'],
            'terms.*.frequency' => ['sometimes', 'string', 'in:daily,weekly,monthly'],
            'terms.*.due_weekday' => ['nullable', 'integer', 'between:1,7'],
            'terms.*.due_day' => ['nullable', 'integer', 'between:1,31'],
            'terms.*.grace_days' => ['sometimes', 'integer', 'between:0,30'],
            // Rent-to-own only (checked in the service).
            'contract_total' => ['sometimes', 'numeric', 'gt:0', 'max:9999999999999999', 'decimal:0,2'],
            'purchase_deposit' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2'],
            'cash_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2'],
        ];
    }
}
