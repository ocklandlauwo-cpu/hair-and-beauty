<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\RentalAgreement;
use App\Models\RentalVehicleChange;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Services\Fleet\AssignmentService;
use App\Services\Rent\RentLedger;
use App\Services\Rent\RentSuspensions;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/* Vehicle V4: rent suspensions, vehicle replacement and collection reconciliation. */

require_once __DIR__.'/fleet_helpers.php';

function v4Date(int $offsetDays): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->addDays($offsetDays)->toDateString();
}

/**
 * A daily 10,000 agreement on vehicle $plate that started $ago days ago, through the real assignment
 * service (so the vehicle is `assigned`).
 *
 * @return array{0: Business, 1: RentalAgreement, 2: User}
 */
function v4Agreement(string $plate, int $ago = 9): array
{
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), $plate);
    $admin = BusinessContext::run($b, fn () => User::factory()->admin()->create(['business_id' => $b->id]));
    $ag = BusinessContext::run($b, function () use ($v, $plate, $ago, $admin) {
        $d = Driver::create(['full_name' => 'Driver '.$plate, 'phone' => '0712 345 678']);
        $a = app(AssignmentService::class)->assign($v, $d, Carbon::parse(v4Date(-$ago), 'Africa/Dar_es_Salaam'), $admin);
        $ag = RentalAgreement::create([
            'vehicle_assignment_id' => $a->id, 'vehicle_id' => $v->id, 'driver_id' => $d->id,
            'starts_on' => v4Date(-$ago), 'status' => 'active', 'deposit_amount' => 0,
        ]);
        $ag->terms()->create(['effective_from' => v4Date(-$ago), 'frequency' => 'daily', 'amount' => 10000, 'grace_days' => 0]);

        return $ag;
    });

    return [$b, $ag, $admin];
}

function v4Ledger(Business $b, RentalAgreement $ag): array
{
    return BusinessContext::run($b, fn () => RentLedger::for(RentalAgreement::find($ag->id)));
}

function v4Suspension(array $over = []): array
{
    return array_merge(['reason' => 'illness', 'starts_on' => v4Date(-5), 'ends_on' => v4Date(-3), 'notes' => 'Hospital note seen'], $over);
}

// ---------------------------------------------------------------- suspensions

it('pauses rent for an approved suspension; earlier arrears stay', function () {
    [$b, $ag] = v4Agreement('SU1');
    fltActAs($b);
    expect(v4Ledger($b, $ag)['totals']['arrears'])->toEqual(90000); // 9 overdue days

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/suspensions", v4Suspension())
        ->assertCreated()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.days', 3);

    expect(v4Ledger($b, $ag)['totals']['arrears'])->toEqual(60000);
});

it('keeps a request pending for a user who cannot approve, then an approver decides', function () {
    [$b, $ag] = v4Agreement('SU2');
    fltActAs($b, ['rent.view', 'rent.manage']);
    $id = $this->postJson("/api/v1/rental-agreements/{$ag->id}/suspensions", v4Suspension())
        ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
    expect(v4Ledger($b, $ag)['totals']['arrears'])->toEqual(90000);
    $this->postJson("/api/v1/rent-suspensions/{$id}/approve")->assertForbidden();

    fltActAs($b, ['rent.view', 'suspensions.approve']);
    $this->postJson("/api/v1/rent-suspensions/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
    expect(v4Ledger($b, $ag)['totals']['arrears'])->toEqual(60000);
    $this->postJson("/api/v1/rent-suspensions/{$id}/reject", ['note' => 'x'])
        ->assertStatus(422)->assertJsonPath('errors.suspension.0', RentSuspensions::NOT_PENDING_REJECT);

    $this->postJson("/api/v1/rent-suspensions/{$id}/cancel", [])->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/rent-suspensions/{$id}/cancel", ['reason' => 'Driver was working'])
        ->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(v4Ledger($b, $ag)['totals']['arrears'])->toEqual(90000);
});

it('rejects a pending request with a note', function () {
    [$b, $ag] = v4Agreement('SU3');
    fltActAs($b, ['rent.view', 'rent.manage']);
    $id = $this->postJson("/api/v1/rental-agreements/{$ag->id}/suspensions", v4Suspension())->json('data.id');

    fltActAs($b);
    $this->postJson("/api/v1/rent-suspensions/{$id}/reject", [])->assertStatus(422)->assertJsonValidationErrors('note');
    $this->postJson("/api/v1/rent-suspensions/{$id}/reject", ['note' => 'No evidence'])
        ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.decision_note', 'No evidence');
    $this->postJson("/api/v1/rent-suspensions/{$id}/approve")
        ->assertStatus(422)->assertJsonPath('errors.suspension.0', RentSuspensions::NOT_PENDING_APPROVE);
    expect(v4Ledger($b, $ag)['totals']['arrears'])->toEqual(90000);
});

it('refuses overlaps, a start before the agreement, more than 90 days and an ended agreement', function () {
    [$b, $ag] = v4Agreement('SU4');
    fltActAs($b);
    $url = "/api/v1/rental-agreements/{$ag->id}/suspensions";

    $this->postJson($url, v4Suspension())->assertCreated();
    $this->postJson($url, v4Suspension(['starts_on' => v4Date(-3), 'ends_on' => v4Date(-1)]))
        ->assertStatus(422)->assertJsonPath('errors.starts_on.0', 'This overlaps another suspension ('.v4Date(-5).' – '.v4Date(-3).').');
    $this->postJson($url, v4Suspension(['starts_on' => v4Date(-20), 'ends_on' => v4Date(-19)]))
        ->assertStatus(422)->assertJsonValidationErrors('starts_on');
    $this->postJson($url, v4Suspension(['starts_on' => v4Date(-2), 'ends_on' => v4Date(90)]))
        ->assertStatus(422)->assertJsonPath('errors.ends_on.0', 'A suspension can be at most 90 days long.');
    $this->postJson($url, v4Suspension(['starts_on' => v4Date(-1), 'ends_on' => v4Date(-2)]))
        ->assertStatus(422)->assertJsonValidationErrors('ends_on');
    $this->postJson($url, v4Suspension(['reason' => 'holiday', 'starts_on' => v4Date(-1), 'ends_on' => v4Date(-1)]))
        ->assertStatus(422)->assertJsonValidationErrors('reason');

    BusinessContext::run($b, fn () => RentalAgreement::whereKey($ag->id)->update(['status' => 'ended', 'ends_on' => v4Date(0)]));
    $this->postJson($url, v4Suspension(['starts_on' => v4Date(-1), 'ends_on' => v4Date(-1)]))
        ->assertStatus(422)->assertJsonPath('errors.agreement.0', 'This agreement has ended.');
});

it('counts a day paused by both the vehicle and a suspension once', function () {
    [$b, $ag] = v4Agreement('SU5', ago: 2);
    fltActAs($b);
    $this->postJson("/api/v1/vehicles/{$ag->vehicle_id}/status", ['status' => 'maintenance', 'reason' => 'Gearbox'])->assertSuccessful();
    $this->postJson("/api/v1/rental-agreements/{$ag->id}/suspensions", v4Suspension(['reason' => 'breakdown', 'starts_on' => v4Date(-2), 'ends_on' => v4Date(0)]))
        ->assertCreated();

    $periods = v4Ledger($b, $ag)['periods'];
    expect(array_column($periods, 'paused_days'))->toBe([1, 1, 1]);
});

it('lists suspensions on the agreement and counts pending ones on the rent list', function () {
    [$b, $ag] = v4Agreement('SU6');
    fltActAs($b, ['rent.view', 'rent.manage']);
    $this->postJson("/api/v1/rental-agreements/{$ag->id}/suspensions", v4Suspension())->assertCreated();

    $this->getJson("/api/v1/rental-agreements/{$ag->id}")
        ->assertOk()->assertJsonPath('data.suspensions.0.status', 'pending')->assertJsonPath('data.suspensions.0.reason', 'illness');
    $this->getJson('/api/v1/rental-agreements')->assertOk()->assertJsonPath('totals.pending_suspensions', 1);
});

// ---------------------------------------------------------------- replacement

it('moves the driver to another vehicle under the same agreement', function () {
    [$b, $ag] = v4Agreement('RE1');
    $newVehicle = fltVehicle($b, fltType($b), 'RE1B');
    fltActAs($b);
    $this->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $ag->id, 'amount' => 20000, 'paid_on' => v4Date(0), 'payment_method' => 'cash'])->assertCreated();
    $before = v4Ledger($b, $ag)['totals'];

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/replace-vehicle", ['vehicle_id' => $newVehicle->id, 'changed_on' => v4Date(0), 'reason' => 'Engine failure'])
        ->assertOk()->assertJsonPath('data.vehicle_id', $newVehicle->id)->assertJsonPath('data.status', 'active');

    BusinessContext::run($b, function () use ($ag, $newVehicle) {
        $a = RentalAgreement::find($ag->id);
        $old = VehicleAssignment::find($ag->vehicle_assignment_id);
        expect($old->ends_on->toDateString())->toBe(v4Date(0))
            ->and($old->end_reason)->toBe('Replaced by RE1B: Engine failure')
            ->and(Vehicle::find($ag->vehicle_id)->status)->toBe('available')
            ->and(Vehicle::find($newVehicle->id)->status)->toBe('assigned')
            ->and($a->assignment->vehicle_id)->toBe($newVehicle->id)
            ->and($a->assignment->ends_on)->toBeNull();
    });
    expect(v4Ledger($b, $ag)['totals'])->toBe($before);

    $this->getJson("/api/v1/rental-agreements/{$ag->id}")
        ->assertOk()
        ->assertJsonPath('data.vehicle.plate_number', 'RE1B')
        ->assertJsonPath('data.vehicle_changes.0.from_vehicle.plate_number', 'RE1')
        ->assertJsonPath('data.vehicle_changes.0.to_vehicle.plate_number', 'RE1B')
        ->assertJsonPath('data.vehicle_changes.0.reason', 'Engine failure')
        ->assertJsonCount(1, 'data.payments');
});

it('keeps a broken-down old vehicle in maintenance', function () {
    [$b, $ag] = v4Agreement('RE2');
    $newVehicle = fltVehicle($b, fltType($b), 'RE2B');
    fltActAs($b);
    $this->postJson("/api/v1/vehicles/{$ag->vehicle_id}/status", ['status' => 'maintenance', 'reason' => 'Gearbox'])->assertSuccessful();

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/replace-vehicle", ['vehicle_id' => $newVehicle->id, 'changed_on' => v4Date(0), 'reason' => 'Gearbox'])->assertOk();
    expect(BusinessContext::run($b, fn () => Vehicle::find($ag->vehicle_id)->status))->toBe('maintenance');
});

it('refuses a bad replacement', function () {
    [$b, $ag] = v4Agreement('RE3', ago: 3);
    $taken = fltVehicle($b, fltType($b), 'RE3T', 'maintenance');
    $free = fltVehicle($b, fltType($b), 'RE3F');
    $free2 = fltVehicle($b, fltType($b), 'RE3G');
    fltActAs($b);
    $url = "/api/v1/rental-agreements/{$ag->id}/replace-vehicle";
    $body = fn (array $over) => array_merge(['vehicle_id' => $free->id, 'changed_on' => v4Date(0), 'reason' => 'Swap'], $over);

    $this->postJson($url, $body(['vehicle_id' => $ag->vehicle_id]))->assertStatus(422)->assertJsonPath('errors.vehicle_id.0', 'Choose a different vehicle.');
    $this->postJson($url, $body(['vehicle_id' => $taken->id]))->assertStatus(422)->assertJsonPath('errors.vehicle_id.0', AssignmentService::VEHICLE_TAKEN);
    $this->postJson($url, $body(['changed_on' => v4Date(1)]))->assertStatus(422)->assertJsonValidationErrors('changed_on');
    $this->postJson($url, $body(['changed_on' => v4Date(-4)]))->assertStatus(422)->assertJsonPath('errors.changed_on.0', 'The change date cannot be before '.v4Date(-3).'.');
    $this->postJson($url, $body(['reason' => '']))->assertStatus(422)->assertJsonValidationErrors('reason');

    // Nothing changed by the refusals (each ran in a rolled-back transaction).
    expect(BusinessContext::run($b, fn () => RentalAgreement::find($ag->id)->vehicle_id))->toBe($ag->vehicle_id);

    $this->postJson($url, $body(['changed_on' => v4Date(-1)]))->assertOk();
    $this->postJson($url, $body(['vehicle_id' => $free2->id, 'changed_on' => v4Date(-1), 'reason' => 'Again']))
        ->assertStatus(422)->assertJsonPath('errors.changed_on.0', 'The change date must be after the last vehicle change ('.v4Date(-1).').');

    fltActAs($b, ['rent.view', 'rent.manage']);
    $this->postJson($url, $body(['vehicle_id' => $free2->id, 'reason' => 'No perm']))->assertForbidden();
});

it('follows the vehicle in use on each day when pausing', function () {
    [$b, $ag] = v4Agreement('RE4', ago: 6);
    $other = fltVehicle($b, fltType($b), 'RE4B');
    BusinessContext::run($b, function () use ($ag, $other) {
        $to = VehicleAssignment::create(['vehicle_id' => $other->id, 'driver_id' => $ag->driver_id, 'starts_on' => v4Date(-2), 'ends_on' => v4Date(-2), 'end_reason' => 'x']);
        RentalVehicleChange::create([
            'rental_agreement_id' => $ag->id, 'from_assignment_id' => $ag->vehicle_assignment_id, 'to_assignment_id' => $to->id,
            'from_vehicle_id' => $ag->vehicle_id, 'to_vehicle_id' => $other->id, 'changed_on' => v4Date(-2), 'reason' => 'x',
        ]);
    });

    $segments = BusinessContext::run($b, fn () => RentLedger::vehicleSegments(collect([RentalAgreement::find($ag->id)]), v4Date(0)))[$ag->id];
    expect($segments)->toBe([
        ['vehicle_id' => $ag->vehicle_id, 'from' => v4Date(-6), 'to' => v4Date(-3)],
        ['vehicle_id' => $other->id, 'from' => v4Date(-2), 'to' => v4Date(0)],
    ]);
});

// ---------------------------------------------------------------- reconciliation

it('reports expected rent and approved collections by method', function () {
    [$b, $ag] = v4Agreement('RC1', ago: 4);
    fltActAs($b);
    $pay = fn (array $over) => $this->postJson('/api/v1/rent-payments', array_merge(['rental_agreement_id' => $ag->id, 'amount' => 10000, 'paid_on' => v4Date(-1), 'payment_method' => 'cash'], $over));
    $pay([])->assertCreated();
    $pay(['amount' => 15000, 'payment_method' => 'nmb'])->assertCreated();
    $voided = $pay(['amount' => 3000])->json('data.id');
    $this->postJson("/api/v1/rent-payments/{$voided}/void", ['reason' => 'x'])->assertOk();
    fltActAs($b, ['rent.view', 'payments.record']);
    $pay(['amount' => 7000, 'paid_on' => v4Date(-2)])->assertCreated(); // pending

    $this->getJson('/api/v1/rent-reconciliation?from='.v4Date(-4).'&to='.v4Date(-1))
        ->assertOk()
        ->assertJsonPath('data.expected', 40000)   // 4 days fell due
        ->assertJsonPath('data.collected', 25000)
        ->assertJsonPath('data.by_method.0.method', 'cash')
        ->assertJsonPath('data.by_method.0.amount', 10000)
        ->assertJsonPath('data.by_method.1.method', 'nmb')
        ->assertJsonPath('data.by_method.1.name', 'NMB')
        ->assertJsonPath('data.pending.amount', 7000)
        ->assertJsonPath('data.voided.count', 1)
        ->assertJsonPath('data.difference', -15000)
        ->assertJsonPath('data.closed', null);

    $this->getJson('/api/v1/rent-reconciliation?from='.v4Date(0).'&to='.v4Date(1))->assertStatus(422)->assertJsonPath('errors.to.0', 'The period cannot end after today.');
});

it('closes a period, locks its payments and reopens with a reason', function () {
    [$b, $ag] = v4Agreement('RC2', ago: 4);
    fltActAs($b, ['rent.view', 'payments.record']);
    $pending = $this->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $ag->id, 'amount' => 7000, 'paid_on' => v4Date(-2), 'payment_method' => 'cash'])->json('data.id');
    fltActAs($b);
    $approved = $this->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $ag->id, 'amount' => 10000, 'paid_on' => v4Date(-1), 'payment_method' => 'cash'])->json('data.id');

    $id = $this->postJson('/api/v1/rent-reconciliations', ['from' => v4Date(-4), 'to' => v4Date(-1), 'counted' => ['cash' => 9500], 'notes' => 'Short 500'])
        ->assertCreated()
        ->assertJsonPath('data.expected', 40000)
        ->assertJsonPath('data.collected', 10000)
        ->assertJsonPath('data.counted.cash', 9500)
        ->assertJsonPath('data.pending_amount', 7000)
        ->json('data.id');

    $lock = 'is in a closed reconciliation ('.v4Date(-4).' – '.v4Date(-1).'). Reopen it first.';
    $this->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $ag->id, 'amount' => 1000, 'paid_on' => v4Date(-3), 'payment_method' => 'cash'])
        ->assertStatus(422)->assertJsonPath('errors.paid_on.0', v4Date(-3).' '.$lock);
    $this->postJson("/api/v1/rent-payments/{$pending}/approve")->assertStatus(422)->assertJsonPath('errors.payment.0', v4Date(-2).' '.$lock);
    $this->postJson("/api/v1/rent-payments/{$pending}/reject", ['reason' => 'x'])->assertStatus(422);
    $this->postJson("/api/v1/rent-payments/{$approved}/void", ['reason' => 'x'])->assertStatus(422);
    // Today is outside the period.
    $this->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $ag->id, 'amount' => 1000, 'paid_on' => v4Date(0), 'payment_method' => 'cash'])->assertCreated();

    $this->getJson('/api/v1/rent-reconciliation?from='.v4Date(-4).'&to='.v4Date(-1))->assertJsonPath('data.closed.id', $id);
    $this->postJson('/api/v1/rent-reconciliations', ['from' => v4Date(-2), 'to' => v4Date(0), 'counted' => []])
        ->assertStatus(422)->assertJsonPath('errors.from.0', 'This period overlaps a closed reconciliation ('.v4Date(-4).' – '.v4Date(-1).').');

    $this->postJson("/api/v1/rent-reconciliations/{$id}/reopen", [])->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/rent-reconciliations/{$id}/reopen", ['reason' => 'Late M-Pesa'])->assertOk()->assertJsonPath('data.reopen_reason', 'Late M-Pesa');
    $this->postJson("/api/v1/rent-payments/{$pending}/approve")->assertOk();
    $this->getJson('/api/v1/rent-reconciliations')->assertOk()->assertJsonPath('data.0.id', $id);
});

it('needs rent.reconcile to close and keeps reconciliations per business', function () {
    [$b1] = v4Agreement('RC3');
    [$b2] = v4Agreement('RC4');
    fltActAs($b1, ['rent.view']);
    $this->postJson('/api/v1/rent-reconciliations', ['from' => v4Date(-1), 'to' => v4Date(-1), 'counted' => []])->assertForbidden();

    fltActAs($b1);
    $this->postJson('/api/v1/rent-reconciliations', ['from' => v4Date(-1), 'to' => v4Date(-1), 'counted' => []])->assertCreated();
    fltActAs($b2);
    $this->getJson('/api/v1/rent-reconciliations')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson('/api/v1/rent-reconciliations', ['from' => v4Date(-1), 'to' => v4Date(-1), 'counted' => []])->assertCreated();
    expect(BusinessContext::run($b1, fn () => DB::table('rent_reconciliations')->count()))->toBe(1);
});
