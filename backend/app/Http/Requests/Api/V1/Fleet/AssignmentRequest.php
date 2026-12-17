<?php

namespace App\Http\Requests\Api\V1\Fleet;

use App\Http\Requests\Api\V1\Rent\RentTermsRules;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class AssignmentRequest extends FormRequest
{
    public const RENT_PERMISSION = 'rent.manage';

    /** assignments.manage is enforced by the route's permission middleware; rent needs rent.manage on top. */
    public function authorize(): bool
    {
        return ! $this->has('rent') || $this->canManageRent();
    }

    protected function failedAuthorization(): void
    {
        throw new HttpResponseException(Permissions::deniedResponse(self::RENT_PERMISSION));
    }

    public function canManageRent(): bool
    {
        return $this->user() !== null && Permissions::has($this->user(), self::RENT_PERMISSION);
    }

    public function rules(): array
    {
        $rules = [
            'vehicle_id' => ['required', 'integer'],
            'driver_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            // FR-05 handover, optional: odometer reading and condition when the driver takes the vehicle.
            'start_mileage' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'start_condition' => ['nullable', 'string', 'max:1000'],
        ];

        if ($this->canManageRent()) {
            $rules['rent'] = ['required', 'array'];
            $rules += RentTermsRules::rules('rent.') + RentTermsRules::contractRules('rent.') + [
                'rent.starts_on' => ['nullable', 'date_format:Y-m-d'],
                'rent.deposit_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2'],
                'rent.notes' => ['nullable', 'string', 'max:2000'],
            ];
        }

        return $rules;
    }
}
