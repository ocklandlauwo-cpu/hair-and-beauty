<?php

namespace App\Http\Controllers\Api\V1\Rent;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Rent\StoreRentalAgreementRequest;
use App\Models\RentalAgreement;
use App\Models\VehicleAssignment;
use App\Services\Rent\RentalAgreements;
use Illuminate\Http\JsonResponse;

class RentalAgreementController extends Controller
{
    public static function row(RentalAgreement $a): array
    {
        $a->loadMissing('terms');

        return [
            'id' => $a->id,
            'vehicle_assignment_id' => $a->vehicle_assignment_id,
            'vehicle_id' => $a->vehicle_id,
            'driver_id' => $a->driver_id,
            'starts_on' => $a->starts_on?->toDateString(),
            'ends_on' => $a->ends_on?->toDateString(),
            'status' => $a->status,
            'deposit_amount' => (float) $a->deposit_amount,
            'notes' => $a->notes,
            'terms' => $a->terms->map(fn ($t) => [
                'id' => $t->id,
                'effective_from' => $t->effective_from->toDateString(),
                'frequency' => $t->frequency,
                'amount' => (float) $t->amount,
                'due_weekday' => $t->due_weekday,
                'grace_days' => $t->grace_days,
            ])->all(),
        ];
    }

    public function store(StoreRentalAgreementRequest $request, RentalAgreements $service): JsonResponse
    {
        $v = $request->validated();
        $assignment = VehicleAssignment::find($v['vehicle_assignment_id']);
        if (! $assignment) {
            $errors = ['vehicle_assignment_id' => ['The selected assignment is invalid.']];

            return response()->json(['message' => $errors['vehicle_assignment_id'][0], 'errors' => $errors], 422);
        }

        $agreement = $service->create($assignment, $v, $v['starts_on'], (float) ($v['deposit_amount'] ?? 0), $v['notes'] ?? null, $request->user());

        return response()->json(['data' => self::row($agreement)], 201);
    }
}
