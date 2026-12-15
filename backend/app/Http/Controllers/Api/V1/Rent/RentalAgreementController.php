<?php

namespace App\Http\Controllers\Api\V1\Rent;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Rent\ChangeRentRequest;
use App\Http\Requests\Api\V1\Rent\CorrectAgreementRequest;
use App\Http\Requests\Api\V1\Rent\StoreRentalAgreementRequest;
use App\Models\RentalAgreement;
use App\Models\RentalTerm;
use App\Models\VehicleAssignment;
use App\Services\Rent\RentalAgreements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    /** Business-scoped: another business's agreement is simply not found. */
    private function find(int $id): RentalAgreement
    {
        return RentalAgreement::findOrFail($id);
    }

    public function update(Request $request, int $agreement): JsonResponse
    {
        $v = $request->validate([
            'deposit_amount' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $a = $this->find($agreement);
        $a->update($v);

        return response()->json(['data' => self::row($a->fresh())]);
    }

    public function previewTerm(Request $request, RentalAgreements $service, int $agreement): JsonResponse
    {
        $v = $request->validate(['effective_from' => ['required', 'date_format:Y-m-d']]);

        return response()->json(['data' => ['effective_from' => $service->snapEffectiveFrom($this->find($agreement), $v['effective_from'])]]);
    }

    public function storeTerm(ChangeRentRequest $request, RentalAgreements $service, int $agreement): JsonResponse
    {
        $a = $service->addTerm($this->find($agreement), $request->validated(), $request->user());

        return response()->json(['data' => self::row($a)], 201);
    }

    public function destroyTerm(RentalAgreements $service, int $agreement, int $term): JsonResponse
    {
        $a = $this->find($agreement);
        $t = RentalTerm::where('rental_agreement_id', $a->id)->findOrFail($term);

        return response()->json(['data' => self::row($service->deleteTerm($a, $t))]);
    }

    public function correct(CorrectAgreementRequest $request, RentalAgreements $service, int $agreement): JsonResponse
    {
        $v = $request->validated();
        $a = $service->correct($this->find($agreement), $v['reason'], $v['starts_on'] ?? null, $v['terms'] ?? [], $request->user());

        return response()->json(['data' => self::row($a)]);
    }
}
