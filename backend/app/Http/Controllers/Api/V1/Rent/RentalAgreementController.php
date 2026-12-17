<?php

namespace App\Http\Controllers\Api\V1\Rent;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Rent\ChangeRentRequest;
use App\Http\Requests\Api\V1\Rent\CorrectAgreementRequest;
use App\Http\Requests\Api\V1\Rent\RentTermsRules;
use App\Http\Requests\Api\V1\Rent\StoreRentalAgreementRequest;
use App\Models\RentalAgreement;
use App\Models\RentalTerm;
use App\Models\RentalVehicleChange;
use App\Models\RentPayment;
use App\Models\RentSuspension;
use App\Models\User;
use App\Models\VehicleAssignment;
use App\Services\Fleet\VehicleStatusService;
use App\Services\Rent\RentalAgreements;
use App\Services\Rent\RentContract;
use App\Services\Rent\RentDepositSettlement;
use App\Services\Rent\RentLedger;
use App\Services\Rent\RentOverview;
use App\Services\Rent\RentOwnershipTransfer;
use App\Services\Rent\RentVehicleReplacement;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
            'kind' => $a->kind,
            'contract_total' => $a->contract_total === null ? null : (float) $a->contract_total,
            'purchase_deposit' => (float) $a->purchase_deposit,
            'cash_value' => $a->cash_value === null ? null : (float) $a->cash_value,
            'terms' => $a->terms->map(fn ($t) => [
                'id' => $t->id,
                'effective_from' => $t->effective_from->toDateString(),
                'frequency' => $t->frequency,
                'amount' => (float) $t->amount,
                'due_weekday' => $t->due_weekday,
                'due_day' => $t->due_day,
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

        $agreement = $service->create($assignment, $v, $v['starts_on'], (float) ($v['deposit_amount'] ?? 0), $v['notes'] ?? null, $request->user(), RentTermsRules::contract($v));

        return response()->json(['data' => self::row($agreement)], 201);
    }

    public function index(Request $request, RentOverview $overview): JsonResponse
    {
        return response()->json($overview->list([
            'status' => (string) $request->query('status', 'all'),
            'behind' => (string) $request->query('behind') === '1',
            'search' => (string) $request->query('search', ''),
            'driver_id' => $request->query('driver_id'),
            'vehicle_id' => $request->query('vehicle_id'),
        ]));
    }

    /** A draft preview of the contract (A4 PDF, marked RASIMU / DRAFT): today's facts and terms, not issued. */
    public function contract(int $agreement): Response
    {
        $a = RentalAgreement::findOrFail($agreement);

        return response(RentContract::pdf(RentContract::view(RentContract::snapshot($a))), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="contract-'.$a->id.'-draft.pdf"',
        ]);
    }

    public function show(int $agreement): JsonResponse
    {
        $a = RentalAgreement::anyStatus()->with(['driver:id,full_name,phone', 'vehicle:id,plate_number', 'assignment:id,starts_on,ends_on', 'terms', 'corrections.correctedBy:id,name'])
            ->findOrFail($agreement);
        $today = Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
        $ledger = RentLedger::for($a, $today);
        $firstTermId = $a->terms->first()?->id;

        return response()->json(['data' => RentOverview::row($a, $ledger, $today, RentOverview::pending([$a->id])[$a->id] ?? null) + [
            'deposit_amount' => (float) $a->deposit_amount,
            'notes' => $a->notes,
            // The latest issued contract version (FR-06), or null.
            'contract_version' => RentContract::summary($a),
            // Set when the agreement was cancelled as entered by mistake.
            'cancellation' => $a->status === 'cancelled' ? [
                'cancelled_at' => $a->cancelled_at?->toIso8601String(),
                'reason' => $a->cancel_reason,
                'by' => $a->cancelled_by ? User::whereKey($a->cancelled_by)->value('name') : null,
            ] : null,
            // SRS decision 8: how the security deposit was settled, or null.
            'deposit_settlement' => RentDepositSettlement::present($a),
            'transfer' => $a->status === 'completed' ? [
                'transferred_on' => $a->transferred_on?->toDateString(),
                'reference' => $a->transfer_reference,
                'notes' => $a->transfer_notes,
                'by' => $a->transferred_by ? ['id' => $a->transferred_by, 'name' => User::whereKey($a->transferred_by)->value('name')] : null,
            ] : null,
            'assignment' => $a->assignment ? [
                'id' => $a->assignment->id,
                'starts_on' => $a->assignment->starts_on->toDateString(),
                'ends_on' => $a->assignment->ends_on?->toDateString(),
            ] : null,
            'terms' => $a->terms->map(fn (RentalTerm $t) => [
                'id' => $t->id,
                'effective_from' => $t->effective_from->toDateString(),
                'frequency' => $t->frequency,
                'amount' => (float) $t->amount,
                'due_weekday' => $t->due_weekday,
                'due_day' => $t->due_day,
                'grace_days' => $t->grace_days,
                'can_delete' => $t->id !== $firstTermId && $t->effective_from->toDateString() > $today,
            ])->all(),
            'corrections' => $a->corrections->sortByDesc('id')->values()->map(fn ($c) => [
                'field' => $c->field,
                'old_value' => $c->old_value,
                'new_value' => $c->new_value,
                'reason' => $c->reason,
                'corrected_by' => $c->correctedBy ? ['id' => $c->correctedBy->id, 'name' => $c->correctedBy->name] : null,
                'created_at' => $c->created_at?->toIso8601String(),
                'rental_term_id' => $c->rental_term_id,
            ])->all(),
            'schedule' => array_reverse($ledger['periods']),
            'payments' => RentPayment::with(RentPaymentController::RELATIONS)->where('rental_agreement_id', $a->id)
                ->orderByDesc('paid_on')->orderByDesc('id')->get()
                ->map(fn (RentPayment $p) => RentPaymentController::row($p))->all(),
            'suspensions' => RentSuspension::with(RentSuspensionController::RELATIONS)->where('rental_agreement_id', $a->id)
                ->orderByDesc('starts_on')->orderByDesc('id')->get()
                ->map(fn (RentSuspension $s) => RentSuspensionController::row($s))->all(),
            'vehicle_changes' => RentalVehicleChange::with(['fromVehicle:id,plate_number', 'toVehicle:id,plate_number', 'changedBy:id,name'])
                ->where('rental_agreement_id', $a->id)->orderByDesc('changed_on')->get()
                ->map(fn (RentalVehicleChange $c) => [
                    'id' => $c->id,
                    'changed_on' => $c->changed_on->toDateString(),
                    'from_vehicle' => $c->fromVehicle ? ['id' => $c->fromVehicle->id, 'plate_number' => $c->fromVehicle->plate_number] : null,
                    'to_vehicle' => $c->toVehicle ? ['id' => $c->toVehicle->id, 'plate_number' => $c->toVehicle->plate_number] : null,
                    'reason' => $c->reason,
                    'changed_by' => $c->changedBy ? ['id' => $c->changedBy->id, 'name' => $c->changedBy->name] : null,
                ])->all(),
        ]]);
    }

    /** Business-scoped: another business's agreement is simply not found. */
    private function find(int $id): RentalAgreement
    {
        return RentalAgreement::anyStatus()->findOrFail($id);
    }

    public function update(Request $request, int $agreement): JsonResponse
    {
        $v = $request->validate([
            'deposit_amount' => ['sometimes', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $a = DB::transaction(function () use ($agreement, $v) {
            // Locked like the settlement, so an edit cannot slip in after a settlement commits.
            $a = RentalAgreement::anyStatus()->whereKey($this->find($agreement)->id)->lockForUpdate()->firstOrFail();
            if (array_key_exists('deposit_amount', $v) && $a->deposit_settled_on !== null && (float) $v['deposit_amount'] !== (float) $a->deposit_amount) {
                throw ValidationException::withMessages(['deposit_amount' => 'The deposit was already settled and can no longer change.']);
            }
            $a->update($v);

            return $a;
        });

        return response()->json(['data' => self::row($a->fresh())]);
    }

    /** Cancels an agreement entered by mistake (rent.manage): it then counts nowhere. */
    public function cancel(Request $request, RentalAgreements $service, int $agreement): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $service->cancel($this->find($agreement), $v['reason'], $request->user());

        return $this->show($agreement);
    }

    /** SRS decision 8: settle the security deposit of an ended agreement (refund, deduct or forfeit). */
    public function settleDeposit(Request $request, int $agreement): JsonResponse
    {
        $v = $request->validate([
            'refunded' => ['required', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'settled_on' => ['required', 'date_format:Y-m-d'],
        ]);
        RentDepositSettlement::settle($this->find($agreement), (float) $v['refunded'], $v['reason'] ?? null, $v['settled_on'], $request->user());

        return $this->show($agreement);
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

    /** Rent-to-own: hand the fully paid vehicle to the driver (needs rent.manage and fleet.manage). */
    public function transfer(Request $request, RentOwnershipTransfer $service, int $agreement): JsonResponse
    {
        $v = $request->validate([
            'transferred_on' => ['required', 'date_format:Y-m-d'],
            'reference' => ['required', 'string', 'max:200'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], ['reference.required' => 'Give the reference of the transfer document or receipt.']);
        $a = $service->transfer($agreement, $v['transferred_on'], trim($v['reference']), $v['notes'] ?? null, $request->user());

        return response()->json(['data' => self::row($a->fresh())]);
    }

    /** V4: move the driver to another vehicle under this agreement (needs rent.manage and assignments.manage). */
    public function replaceVehicle(Request $request, RentVehicleReplacement $service, int $agreement): JsonResponse
    {
        $v = $request->validate([
            'vehicle_id' => ['required', 'integer'],
            'changed_on' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $a = $service->replace($agreement, (int) $v['vehicle_id'], $v['changed_on'], trim($v['reason']), $request->user());

        return response()->json(['data' => self::row($a->fresh())]);
    }

    public function correct(CorrectAgreementRequest $request, RentalAgreements $service, int $agreement): JsonResponse
    {
        $v = $request->validated();
        $contract = array_intersect_key($v, array_flip(['contract_total', 'purchase_deposit', 'cash_value']));
        $a = $service->correct($this->find($agreement), $v['reason'], $v['starts_on'] ?? null, $v['terms'] ?? [], $request->user(), $contract);

        return response()->json(['data' => self::row($a)]);
    }
}
