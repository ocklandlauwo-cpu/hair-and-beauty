<?php

namespace App\Services\Rent;

use App\Models\RentalAgreement;
use App\Models\User;
use App\Models\VehicleAssignment;
use App\Services\Fleet\VehicleStatusService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Creating a rent agreement for an assignment and ending it with the assignment. */
class RentalAgreements
{
    public const EXISTS = 'This assignment already has a rent agreement.';

    /**
     * @param  array{frequency: string, amount: numeric, due_weekday?: ?int, grace_days?: ?int}  $terms
     */
    public function create(VehicleAssignment $a, array $terms, string $startsOn, float $deposit, ?string $notes, User $by): RentalAgreement
    {
        try {
            return DB::transaction(function () use ($a, $terms, $startsOn, $deposit, $notes, $by) {
                /** @var VehicleAssignment|null $locked */
                $locked = VehicleAssignment::whereKey($a->id)->lockForUpdate()->first();
                if ($locked === null || $locked->ends_on !== null) {
                    throw ValidationException::withMessages(['vehicle_assignment_id' => 'This assignment is not open.']);
                }
                if (RentalAgreement::where('vehicle_assignment_id', $locked->id)->exists()) {
                    throw ValidationException::withMessages(['vehicle_assignment_id' => self::EXISTS]);
                }
                if ($startsOn < $locked->starts_on->toDateString()) {
                    throw ValidationException::withMessages(['starts_on' => 'The rent start cannot be before the assignment start.']);
                }
                if ($startsOn > Carbon::now(VehicleStatusService::TIMEZONE)->toDateString()) {
                    throw ValidationException::withMessages(['starts_on' => 'The rent start cannot be in the future.']);
                }

                $agreement = RentalAgreement::create([
                    'vehicle_assignment_id' => $locked->id, 'vehicle_id' => $locked->vehicle_id, 'driver_id' => $locked->driver_id,
                    'starts_on' => $startsOn, 'status' => 'active', 'deposit_amount' => $deposit,
                    'notes' => $notes, 'created_by' => $by->id,
                ]);
                $agreement->terms()->create([
                    'effective_from' => $startsOn, 'frequency' => $terms['frequency'], 'amount' => $terms['amount'],
                    'due_weekday' => $terms['frequency'] === 'weekly' ? ($terms['due_weekday'] ?? null) : null,
                    'grace_days' => (int) ($terms['grace_days'] ?? 0), 'created_by' => $by->id,
                ]);

                return $agreement;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['vehicle_assignment_id' => self::EXISTS]);
        }
    }

    /** Ends the assignment's active agreement on the assignment's end date. Call after `ends_on` is set. */
    public function endFor(VehicleAssignment $a, User $by): void
    {
        RentalAgreement::where('vehicle_assignment_id', $a->id)->where('status', 'active')->lockForUpdate()->first()
            ?->update(['ends_on' => $a->ends_on->toDateString(), 'status' => 'ended', 'ended_by' => $by->id]);
    }
}
