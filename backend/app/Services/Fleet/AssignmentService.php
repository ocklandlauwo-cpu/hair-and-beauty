<?php

namespace App\Services\Fleet;

use App\Models\Driver;
use App\Models\RentalAgreement;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Services\Rent\RentalAgreements;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Assigning a driver to a vehicle and ending it: the rules, the vehicle status side effect and history. */
class AssignmentService
{
    public const VEHICLE_TAKEN = 'This vehicle is not available.';

    public const DRIVER_TAKEN = 'This driver already has a vehicle.';

    public function __construct(private readonly VehicleStatusService $statuses, private readonly RentalAgreements $rentals) {}

    /** Calendar dates compare as Y-m-d strings so the timezone of the parsed date cannot skew them. */
    private function today(): string
    {
        return Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
    }

    public function assign(Vehicle $vehicle, Driver $driver, Carbon $startsOn, User $by): VehicleAssignment
    {
        if ($startsOn->toDateString() > $this->today()) {
            throw ValidationException::withMessages(['starts_on' => 'The start date cannot be in the future.']);
        }

        try {
            return DB::transaction(function () use ($vehicle, $driver, $startsOn, $by) {
                // Lock order: vehicle, then driver (as VehicleStatusService does).
                /** @var Vehicle $v */
                $v = Vehicle::whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
                /** @var Driver $d */
                $d = Driver::whereKey($driver->id)->lockForUpdate()->firstOrFail();

                if ($v->status !== 'available' || VehicleAssignment::where('vehicle_id', $v->id)->whereNull('ends_on')->exists()) {
                    throw ValidationException::withMessages(['vehicle_id' => self::VEHICLE_TAKEN]);
                }
                if (VehicleAssignment::where('driver_id', $d->id)->whereNull('ends_on')->exists()) {
                    throw ValidationException::withMessages(['driver_id' => self::DRIVER_TAKEN]);
                }
                if ($d->status !== 'active') {
                    throw ValidationException::withMessages(['driver_id' => 'This driver is not active.']);
                }
                // No two assignments on the same days: rent would be counted twice. Assignments whose
                // agreement was cancelled as entered by mistake do not count.
                $start = $startsOn->toDateString();
                foreach (['vehicle_id' => [$v->id, 'vehicle'], 'driver_id' => [$d->id, 'driver']] as $column => [$id, $who]) {
                    // Skipped only when every agreement it had was cancelled (none live): one that took a
                    // new agreement after a cancel still counts.
                    $agreements = fn (string $op) => fn ($q) => $q->selectRaw('1')->from('rental_agreements')
                        ->whereColumn('rental_agreements.vehicle_assignment_id', 'vehicle_assignments.id')
                        ->where('rental_agreements.status', $op, 'cancelled');
                    $endedAfter = VehicleAssignment::where($column, $id)->whereNotNull('ends_on')->where('ends_on', '>', $start)
                        ->where(fn ($q) => $q->whereNotExists($agreements('='))->orWhereExists($agreements('<>')))
                        ->max('ends_on');
                    if ($endedAfter !== null) {
                        $day = Carbon::parse($endedAfter)->toDateString();
                        throw ValidationException::withMessages(['starts_on' => "This {$who}'s previous assignment ended on {$day}: a new one cannot start before that."]);
                    }
                }

                $assignment = VehicleAssignment::create([
                    'vehicle_id' => $v->id, 'driver_id' => $d->id,
                    'starts_on' => $startsOn->toDateString(), 'assigned_by' => $by->id,
                ]);
                $this->statuses->transition($v, 'assigned', "Assigned to {$d->full_name}", $by);

                return $assignment;
            });
        } catch (UniqueConstraintViolationException $e) {
            // A race lost to the partial unique indexes: same answer as the pre-checks.
            if (str_contains($e->getMessage(), 'vehicle_assignments_open_driver_unique')) {
                throw ValidationException::withMessages(['driver_id' => self::DRIVER_TAKEN]);
            }
            throw ValidationException::withMessages(['vehicle_id' => self::VEHICLE_TAKEN]);
        }
    }

    /** With $keepRent (V4 vehicle replacement) the rent agreement is left open: the caller moves it to the new assignment. */
    public function end(VehicleAssignment $assignment, Carbon $endsOn, string $reason, User $by, bool $keepRent = false): VehicleAssignment
    {
        if ($endsOn->toDateString() > $this->today()) {
            throw ValidationException::withMessages(['ends_on' => 'The end date cannot be in the future.']);
        }

        return DB::transaction(function () use ($assignment, $endsOn, $reason, $by, $keepRent) {
            // Vehicle first, then the assignment, so a concurrent status change cannot interleave.
            /** @var Vehicle $v */
            $v = Vehicle::whereKey($assignment->vehicle_id)->lockForUpdate()->firstOrFail();
            /** @var VehicleAssignment $a */
            $a = VehicleAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();

            if ($a->ends_on !== null) {
                throw ValidationException::withMessages(['ends_on' => 'This assignment has already ended.']);
            }
            if ($endsOn->toDateString() < $a->starts_on->toDateString()) {
                throw ValidationException::withMessages(['ends_on' => 'The end date cannot be before the start date.']);
            }

            $rentStart = RentalAgreement::where('vehicle_assignment_id', $a->id)->where('status', 'active')->value('starts_on');
            if ($rentStart !== null && Carbon::parse($rentStart)->toDateString() > $endsOn->toDateString()) {
                throw ValidationException::withMessages(['ends_on' => "The end date cannot be before the rent agreement's start (".Carbon::parse($rentStart)->toDateString().').']);
            }

            $a->update(['ends_on' => $endsOn->toDateString(), 'end_reason' => $reason, 'ended_by' => $by->id]);
            if (! $keepRent) {
                $this->rentals->endFor($a, $by);
            }

            // Maintenance / accident keep their status; only `assigned` returns to `available`.
            if ($v->status === 'assigned') {
                $this->statuses->transition($v, 'available', 'Assignment ended', $by);
            }

            return $a;
        });
    }
}
