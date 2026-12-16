<?php

namespace App\Services\Fleet;

use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Models\VehicleStatusChange;
use App\Services\Rent\RentalAgreements;
use App\Support\Subscription\Entitlements;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Manual vehicle status changes: the rules, the assignment side effects and the history row. */
class VehicleStatusService
{
    public const TIMEZONE = 'Africa/Dar_es_Salaam';

    public const TRANSFERRED = 'This vehicle was transferred to its driver.';

    public function __construct(private readonly RentalAgreements $rentals) {}

    public function change(Vehicle $vehicle, string $to, ?string $reason, User $by): Vehicle
    {
        if (! in_array($to, Vehicle::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'Unknown vehicle status.']);
        }
        if ($to === 'assigned') {
            throw ValidationException::withMessages(['status' => 'A vehicle becomes assigned only by assigning a driver.']);
        }
        if ($to === 'transferred') {
            throw ValidationException::withMessages(['status' => 'A vehicle is transferred only by completing its rent-to-own agreement.']);
        }

        return DB::transaction(function () use ($vehicle, $to, $reason, $by) {
            /** @var Vehicle $v */
            $v = Vehicle::whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
            $from = $v->status;

            if ($from === 'transferred') {
                throw ValidationException::withMessages(['status' => self::TRANSFERRED]);
            }
            if ($from === $to) {
                throw ValidationException::withMessages(['status' => "The vehicle is already {$to}."]);
            }

            /** @var VehicleAssignment|null $open */
            $open = VehicleAssignment::where('vehicle_id', $v->id)->whereNull('ends_on')->lockForUpdate()->first();

            $target = $to;
            if ($to === 'available' && $open !== null) {
                if (! in_array($from, ['maintenance', 'accident'], true)) {
                    throw ValidationException::withMessages(['status' => "End the driver's assignment first."]);
                }
                // Back from repairs to the same driver.
                $target = 'assigned';
            }

            $counted = fn (string $s) => in_array($s, Vehicle::COUNTED, true);
            if ($counted($target) && ! $counted($from)) {
                Entitlements::forUser($by)?->lockAndAssertCanAdd('vehicles');
            }

            if (in_array($to, ['stolen', 'disposed'], true) && $open !== null) {
                $open->update([
                    'ends_on' => Carbon::now(self::TIMEZONE)->toDateString(),
                    'end_reason' => $to,
                    'ended_by' => $by->id,
                ]);
                $this->rentals->endFor($open, $by);
            }

            $this->transition($v, $target, $reason, $by);

            return $v;
        });
    }

    /** Internal: set the status (including `assigned`, which only assignments use) and write the history row. */
    public function transition(Vehicle $v, string $to, ?string $reason, User $by): void
    {
        $from = $v->status;
        $v->update(['status' => $to]);

        VehicleStatusChange::create([
            'vehicle_id' => $v->id, 'from_status' => $from, 'to_status' => $to,
            'reason' => $reason, 'changed_by' => $by->id,
        ]);
    }
}
