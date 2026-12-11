<?php

namespace App\Http\Requests\Api\V1\Fleet;

use Illuminate\Foundation\Http\FormRequest;

class VehicleStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // fleet.manage is enforced by the route's permission middleware
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'string'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
