<?php

namespace App\Services\Rent;

use App\Models\RentalAgreement;
use App\Models\RentalVehicleChange;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Services\Fleet\AssignmentService;
use App\Services\Fleet\VehicleStatusService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves a driver to another vehicle under the same rent agreement (Vehicle V4, SRS FR-09). In one
 * transaction: the old assignment ends on the change date (rent kept), the driver is assigned to the
 * new vehicle from that date, the agreement follows the new assignment and a rental_vehicle_changes
 * row keeps the history. Terms, payments and arrears carry on; paused days follow the vehicle in use
 * on each day (RentLedger::vehicleSegments).
 */
final class RentVehicleReplacement
{
    public function __construct(private readonly AssignmentService $assignments) {}

    public function replace(int $agreementId, int $vehicleId, string $changedOn, string $reason, User $by): RentalAgreement
    {
        if ($changedOn > Carbon::now(VehicleStatusService::TIMEZONE)->toDateString()) {
            throw ValidationException::withMessages(['changed_on' => 'The change date cannot be in the future.']);
        }

        return DB::transaction(function () use ($agreementId, $vehicleId, $changedOn, $reason, $by) {
            $a = RentalAgreement::whereKey($agreementId)->lockForUpdate()->firstOrFail();
            if ($a->status !== 'active') {
                throw ValidationException::withMessages(['agreement' => RentalAgreements::ENDED]);
            }
            $old = VehicleAssignment::whereKey($a->vehicle_assignment_id)->first();
            if ($old === null || $old->ends_on !== null) {
                throw ValidationException::withMessages(['agreement' => 'This agreement has no open assignment.']);
            }
            if ($vehicleId === (int) $a->vehicle_id) {
                throw ValidationException::withMessages(['vehicle_id' => 'Choose a different vehicle.']);
            }
            // Business-scoped: another business's vehicle is simply not found.
            $vehicle = Vehicle::find($vehicleId);
            if ($vehicle === null) {
                throw ValidationException::withMessages(['vehicle_id' => 'The selected vehicle is invalid.']);
            }

            $earliest = max($old->starts_on->toDateString(), $a->starts_on->toDateString());
            if ($changedOn < $earliest) {
                throw ValidationException::withMessages(['changed_on' => "The change date cannot be before {$earliest}."]);
            }
            $last = RentalVehicleChange::where('rental_agreement_id', $a->id)->max('changed_on');
            if ($last !== null && $changedOn <= Carbon::parse($last)->toDateString()) {
                throw ValidationException::withMessages(['changed_on' => 'The change date must be after the last vehicle change ('.Carbon::parse($last)->toDateString().').']);
            }

            $date = Carbon::parse($changedOn, VehicleStatusService::TIMEZONE);
            $this->assignments->end($old, $date, "Replaced by {$vehicle->plate_number}: {$reason}", $by, keepRent: true);
            $new = $this->assignments->assign($vehicle, $a->driver, $date, $by);

            RentalVehicleChange::create([
                'rental_agreement_id' => $a->id,
                'from_assignment_id' => $old->id, 'to_assignment_id' => $new->id,
                'from_vehicle_id' => $old->vehicle_id, 'to_vehicle_id' => $vehicle->id,
                'changed_on' => $changedOn, 'reason' => $reason, 'changed_by' => $by->id,
            ]);
            $a->update(['vehicle_assignment_id' => $new->id, 'vehicle_id' => $vehicle->id]);

            return $a;
        });
    }
}
