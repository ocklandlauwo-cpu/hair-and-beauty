<?php

namespace App\Http\Requests\Api\V1\Rent;

use App\Rules\ActivePaymentMethod;
use Illuminate\Foundation\Http\FormRequest;

class StoreRentPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // payments.record is enforced by the route's permission middleware
    }

    /** References compare case-insensitively with whitespace collapsed; blank means none. */
    protected function prepareForValidation(): void
    {
        if ($this->has('reference')) {
            $ref = is_string($this->input('reference')) ? trim(preg_replace('/\s+/u', ' ', $this->input('reference'))) : $this->input('reference');
            $this->merge(['reference' => $ref === '' ? null : $ref]);
        }
    }

    public function rules(): array
    {
        return [
            'rental_agreement_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999999', 'decimal:0,2'],
            'paid_on' => ['required', 'date_format:Y-m-d'],
            'payment_method' => ['required', 'string', new ActivePaymentMethod],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
