<?php

namespace App\Http\Controllers\Api\V1\Platform\Concerns;

use Illuminate\Http\JsonResponse;

/** The 422 for retail-only Super Admin actions (modules, shops) aimed at a vehicle business. */
trait RefusesVehicleBusiness
{
    private function typeMismatch(): JsonResponse
    {
        return response()->json([
            'code' => 'business_type_mismatch',
            'message' => "This feature isn't available for this type of business.",
        ], 422);
    }
}
