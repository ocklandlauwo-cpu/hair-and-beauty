<?php

namespace App\Http\Requests\Api\V1\Fleet;

use Illuminate\Foundation\Http\FormRequest;

class AssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // assignments.manage is enforced by the route's permission middleware
    }

    public function rules(): array
    {
        return [
            'vehicle_id' => ['required', 'integer'],
            'driver_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
