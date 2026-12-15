<?php

namespace App\Http\Requests\Api\V1\Rent;

use Illuminate\Foundation\Http\FormRequest;

class VoidRentPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // payments.void is enforced by the route's permission middleware
    }

    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'max:500']];
    }
}
