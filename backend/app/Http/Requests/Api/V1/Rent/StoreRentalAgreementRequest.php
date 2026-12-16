<?php

namespace App\Http\Requests\Api\V1\Rent;

use Illuminate\Foundation\Http\FormRequest;

class StoreRentalAgreementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // rent.manage is enforced by the route's permission middleware
    }

    public function rules(): array
    {
        return RentTermsRules::rules() + RentTermsRules::contractRules() + [
            'vehicle_assignment_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
