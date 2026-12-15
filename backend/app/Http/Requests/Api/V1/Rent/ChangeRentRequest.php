<?php

namespace App\Http\Requests\Api\V1\Rent;

use Illuminate\Foundation\Http\FormRequest;

class ChangeRentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // rent.manage is enforced by the route's permission middleware
    }

    public function rules(): array
    {
        return RentTermsRules::rules() + [
            'effective_from' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
