<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Api\V1\Fleet\Concerns\MapsVehicleUniqueViolations;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Fleet\VehicleStatusRequest;
use App\Models\Vehicle;
use App\Services\Fleet\VehicleStatusService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;

class VehicleStatusController extends Controller
{
    use MapsVehicleUniqueViolations;

    public function store(VehicleStatusRequest $request, VehicleStatusService $service, int $id): JsonResponse
    {
        $vehicle = Vehicle::findOrFail($id);
        $reason = $request->validated('reason');

        try {
            $vehicle = $service->change($vehicle, $request->validated('status'), $reason === null || trim($reason) === '' ? null : trim($reason), $request->user());
        } catch (UniqueConstraintViolationException $e) {
            throw $this->vehicleUniqueViolation($e);
        }

        return response()->json(['data' => ['id' => $vehicle->id, 'status' => $vehicle->status]]);
    }
}
