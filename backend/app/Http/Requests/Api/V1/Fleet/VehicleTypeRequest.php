<?php

namespace App\Http\Requests\Api\V1\Fleet;

use App\Models\VehicleType;
use Illuminate\Foundation\Http\FormRequest;

/** Create (POST) and update (PUT) of a vehicle type; both need fleet.manage. */
class VehicleTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // fleet.manage is enforced by the route's permission middleware
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    public function rules(): array
    {
        $id = $this->route('vehicleType');
        // A PUT may send only is_active (activate/deactivate); name stays required on create.
        $nameRule = $this->isMethod('PUT') || $this->isMethod('PATCH') ? 'sometimes' : null;

        return [
            'name' => array_filter([$nameRule, 'required', 'string', 'max:60', function ($attr, $value, $fail) use ($id) {
                $q = VehicleType::whereRaw('lower(name) = ?', [mb_strtolower((string) $value)]);
                if ($id !== null) {
                    $q->where('id', '<>', $id);
                }
                if ($q->exists()) {
                    $fail('A vehicle type with this name already exists.');
                }
            }]),
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
