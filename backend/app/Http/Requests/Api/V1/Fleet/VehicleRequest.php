<?php

namespace App\Http\Requests\Api\V1\Fleet;

use App\Models\Vehicle;
use App\Models\VehicleType;
use App\Support\PlateNumber;
use Illuminate\Foundation\Http\FormRequest;

/** Create (POST) and update (PUT) of a vehicle; both need fleet.manage. Status is changed elsewhere. */
class VehicleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // fleet.manage is enforced by the route's permission middleware
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        if (is_string($this->input('plate_number'))) {
            $merge['plate_number'] = PlateNumber::normalize($this->input('plate_number'));
        }
        foreach (['make', 'model', 'colour', 'chassis_number', 'engine_number', 'notes'] as $k) {
            if (is_string($this->input($k))) {
                $v = trim($this->input($k));
                $merge[$k] = $v === '' ? null : $v;
            }
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        $current = $this->route('vehicle') !== null ? Vehicle::find($this->route('vehicle')) : null;
        $unique = fn (string $column, string $label) => function ($attr, $value, $fail) use ($column, $label, $current) {
            if ($value === null || ($current !== null && $current->status === 'disposed')) {
                return;
            }
            $q = Vehicle::where($column, $value)->where('status', '<>', 'disposed');
            if ($current !== null) {
                $q->where('id', '<>', $current->id);
            }
            if ($q->exists()) {
                $fail("A vehicle with this {$label} already exists.");
            }
        };

        return [
            'vehicle_type_id' => ['required', 'integer', function ($attr, $value, $fail) use ($current) {
                $type = VehicleType::find($value);
                if ($type === null) {
                    $fail('The selected vehicle type is invalid.');
                } elseif (! $type->is_active && ($current === null || (int) $current->vehicle_type_id !== (int) $value)) {
                    $fail('This vehicle type is not active.');
                }
            }],
            'plate_number' => ['required', 'string', 'max:20', $unique('plate_number', 'plate number')],
            'make' => ['nullable', 'string', 'max:60'],
            'model' => ['nullable', 'string', 'max:60'],
            'year' => ['nullable', 'integer', 'between:1950,'.((int) date('Y') + 1)],
            'colour' => ['nullable', 'string', 'max:30'],
            'chassis_number' => ['nullable', 'string', 'max:60', $unique('chassis_number', 'chassis number')],
            'engine_number' => ['nullable', 'string', 'max:60', $unique('engine_number', 'engine number')],
            'purchase_date' => ['nullable', 'date'],
            'purchase_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
