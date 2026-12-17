<?php

namespace App\Http\Requests\Api\V1\Fleet;

use Illuminate\Foundation\Http\FormRequest;

class EndAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // assignments.manage is enforced by the route's permission middleware
    }

    public function rules(): array
    {
        return [
            'ends_on' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:255'],
            // FR-05 return, optional: odometer reading and condition when the vehicle comes back.
            'end_mileage' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'end_condition' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
