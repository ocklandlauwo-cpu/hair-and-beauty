<?php

namespace App\Services\Rent;

use App\Models\RentalAgreement;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Services\Fleet\AssignmentService;
use App\Services\Fleet\VehicleStatusService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ownership transfer of a fully paid rent-to-own vehicle (SRS FR-14). In one transaction: the
 * assignment ends on the transfer date (agreement kept), the agreement becomes `completed` with the
 * transfer record, and the vehicle becomes `transferred` (history row). Nothing is deleted.
 */
final class RentOwnershipTransfer
{
    public const NOT_RTO = 'Only a rent-to-own agreement can transfer ownership.';

    public const NOT_PAID = 'The contract is not fully paid yet.';

    public function __construct(private readonly AssignmentService $assignments, private readonly VehicleStatusService $statuses) {}

    public function transfer(int $agreementId, string $transferredOn, string $reference, ?string $notes, User $by): RentalAgreement
    {
        if ($transferredOn > Carbon::now(VehicleStatusService::TIMEZONE)->toDateString()) {
            throw ValidationException::withMessages(['transferred_on' => 'The transfer date cannot be in the future.']);
        }

        return DB::transaction(function () use ($agreementId, $transferredOn, $reference, $notes, $by) {
            $a = RentalAgreement::with('driver:id,full_name')->whereKey($agreementId)->lockForUpdate()->firstOrFail();
            if ($a->kind !== 'rent_to_own') {
                throw ValidationException::withMessages(['agreement' => self::NOT_RTO]);
            }
            if ($a->status !== 'active') {
                throw ValidationException::withMessages(['agreement' => RentalAgreements::ENDED]);
            }
            if ($transferredOn < $a->starts_on->toDateString()) {
                throw ValidationException::withMessages(['transferred_on' => 'The transfer date cannot be before the agreement start ('.$a->starts_on->toDateString().').']);
            }
            if (! (RentLedger::for($a)['totals']['paid_off'] ?? false)) {
                throw ValidationException::withMessages(['agreement' => self::NOT_PAID]);
            }

            $assignment = VehicleAssignment::whereKey($a->vehicle_assignment_id)->first();
            if ($assignment !== null && $assignment->ends_on === null) {
                if ($transferredOn < $assignment->starts_on->toDateString()) {
                    throw ValidationException::withMessages(['transferred_on' => 'The transfer date cannot be before the assignment start.']);
                }
                $this->assignments->end($assignment, Carbon::parse($transferredOn, VehicleStatusService::TIMEZONE), 'Ownership transferred', $by, keepRent: true);
            }

            $a->update([
                'status' => 'completed', 'ends_on' => $transferredOn, 'ended_by' => $by->id,
                'transferred_on' => $transferredOn, 'transfer_reference' => $reference,
                'transfer_notes' => $notes, 'transferred_by' => $by->id,
            ]);

            $vehicle = Vehicle::whereKey($a->vehicle_id)->lockForUpdate()->firstOrFail();
            $this->statuses->transition($vehicle, 'transferred', 'Ownership transferred to '.($a->driver?->full_name ?? 'the driver'), $by);

            return $a;
        });
    }
}
