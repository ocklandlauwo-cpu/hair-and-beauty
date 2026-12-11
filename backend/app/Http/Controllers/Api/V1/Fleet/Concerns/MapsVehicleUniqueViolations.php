<?php

namespace App\Http\Controllers\Api\V1\Fleet\Concerns;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/** A race on plate/chassis/engine hits the partial unique index; answer 422 on the field, never 500. */
trait MapsVehicleUniqueViolations
{
    private function vehicleUniqueViolation(UniqueConstraintViolationException $e): ValidationException
    {
        $message = $e->getMessage();
        foreach (['chassis' => 'chassis number', 'engine' => 'engine number'] as $key => $label) {
            if (str_contains($message, "vehicles_business_{$key}_unique")) {
                return ValidationException::withMessages(["{$key}_number" => "A vehicle with this {$label} already exists."]);
            }
        }

        return ValidationException::withMessages(['plate_number' => 'A vehicle with this plate number already exists.']);
    }
}
