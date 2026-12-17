<?php

use App\Models\Driver;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Models\VehicleStatusChange;
use App\Support\BusinessContext;
use Carbon\Carbon;

/* Vehicle V1, Task 8: driver-to-vehicle assignments API. */

/* Rent (V2): these V1 tests act as a role without rent.manage, so assigning needs no rent agreement. */
require_once __DIR__.'/fleet_helpers.php';

function asgToday(): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->toDateString();
}

function asgDriver(App\Models\Business $b, string $phone, string $status = 'active'): Driver
{
    return BusinessContext::run($b, fn () => Driver::create(['full_name' => 'Driver '.$phone, 'phone' => $phone, 'status' => $status]));
}

function asgRaw(App\Models\Business $b, Vehicle $v, Driver $d, string $start = '2026-01-01'): VehicleAssignment
{
    return BusinessContext::run($b, fn () => VehicleAssignment::create(['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => $start]));
}

function asgStatus(App\Models\Business $b, Vehicle $v): string
{
    return BusinessContext::run($b, fn () => Vehicle::find($v->id)->status);
}

function asgHistory(App\Models\Business $b, Vehicle $v): array
{
    return BusinessContext::run($b, fn () => VehicleStatusChange::where('vehicle_id', $v->id)->orderBy('id')->get()->map(fn ($c) => "{$c->from_status}>{$c->to_status}")->all());
}

it('assigns a driver, sets the vehicle assigned and writes history', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'AS1');
    $d = asgDriver($b, '255700000101');
    $user = fltActAs($b, ['fleet.view', 'assignments.manage']);

    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => asgToday()])
        ->assertCreated()
        ->assertJsonPath('data.vehicle.plate_number', 'AS1')
        ->assertJsonPath('data.driver.full_name', 'Driver 255700000101')
        ->assertJsonPath('data.ends_on', null);

    expect(asgStatus($b, $v))->toBe('assigned')
        ->and(asgHistory($b, $v))->toBe(['available>assigned']);
    $a = BusinessContext::run($b, fn () => VehicleAssignment::first());
    expect($a->assigned_by)->toBe($user->id);
});

it('refuses a future start date', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'AS2');
    $d = asgDriver($b, '255700000102');
    fltActAs($b, ['fleet.view', 'assignments.manage']);

    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => Carbon::now('Africa/Dar_es_Salaam')->addDay()->toDateString()])
        ->assertStatus(422)->assertJsonValidationErrors('starts_on');
    expect(asgStatus($b, $v))->toBe('available');
});

it('refuses a vehicle that is not available', function (string $status) {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'AS3', $status);
    $d = asgDriver($b, '255700000103');
    fltActAs($b, ['fleet.view', 'assignments.manage']);

    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => asgToday()])
        ->assertStatus(422)->assertJsonPath('errors.vehicle_id.0', 'This vehicle is not available.');
})->with(['maintenance', 'accident', 'assigned', 'stolen', 'disposed']);

it('refuses an inactive or blacklisted driver', function (string $status) {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'AS4');
    $d = asgDriver($b, '255700000104', $status);
    fltActAs($b, ['fleet.view', 'assignments.manage']);

    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => asgToday()])
        ->assertStatus(422)->assertJsonPath('errors.driver_id.0', 'This driver is not active.');
    expect(asgStatus($b, $v))->toBe('available');
})->with(['inactive', 'blacklisted']);

it('refuses a driver who already has a vehicle', function () {
    $b = fltBusiness();
    $t = fltType($b);
    $v1 = fltVehicle($b, $t, 'AS5A', 'assigned');
    $v2 = fltVehicle($b, $t, 'AS5B');
    $d = asgDriver($b, '255700000105');
    asgRaw($b, $v1, $d);
    fltActAs($b, ['fleet.view', 'assignments.manage']);

    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v2->id, 'driver_id' => $d->id, 'starts_on' => asgToday()])
        ->assertStatus(422)->assertJsonPath('errors.driver_id.0', 'This driver already has a vehicle.');
    expect(asgStatus($b, $v2))->toBe('available');
});

it('answers 422, not 500, when an open assignment was inserted behind the vehicle check', function () {
    $b = fltBusiness();
    $t = fltType($b);
    $v = fltVehicle($b, $t, 'AS6');                 // still `available`, as if the race winner had not flipped it yet
    $other = asgDriver($b, '255700000106');
    $mine = asgDriver($b, '255700000107');
    asgRaw($b, $v, $other);
    fltActAs($b, ['fleet.view', 'assignments.manage']);

    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $mine->id, 'starts_on' => asgToday()])
        ->assertStatus(422)->assertJsonPath('errors.vehicle_id.0', 'This vehicle is not available.');
});

it('ends an assignment, returns the vehicle to available and records the reason', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'AS8', 'assigned');
    $d = asgDriver($b, '255700000110');
    $a = asgRaw($b, $v, $d, '2026-01-01');
    $user = fltActAs($b, ['fleet.view', 'assignments.manage']);

    $this->postJson("/api/v1/assignments/{$a->id}/end", ['ends_on' => asgToday(), 'reason' => 'Returned'])
        ->assertOk()->assertJsonPath('data.end_reason', 'Returned')->assertJsonPath('data.ends_on', asgToday());

    expect(asgStatus($b, $v))->toBe('available')
        ->and(asgHistory($b, $v))->toBe(['assigned>available']);
    expect(BusinessContext::run($b, fn () => VehicleAssignment::find($a->id)->ended_by))->toBe($user->id);
});

it('validates end dates and double ends', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'AS9', 'assigned');
    $d = asgDriver($b, '255700000111');
    $a = asgRaw($b, $v, $d, '2026-01-10');
    fltActAs($b, ['fleet.view', 'assignments.manage']);

    $this->postJson("/api/v1/assignments/{$a->id}/end", ['ends_on' => '2026-01-09', 'reason' => 'x'])->assertStatus(422)->assertJsonValidationErrors('ends_on');
    $this->postJson("/api/v1/assignments/{$a->id}/end", ['ends_on' => Carbon::now('Africa/Dar_es_Salaam')->addDay()->toDateString(), 'reason' => 'x'])->assertStatus(422)->assertJsonValidationErrors('ends_on');
    $this->postJson("/api/v1/assignments/{$a->id}/end", ['ends_on' => '2026-01-10'])->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/assignments/{$a->id}/end", ['ends_on' => '2026-01-10', 'reason' => 'ok'])->assertOk();
    $this->postJson("/api/v1/assignments/{$a->id}/end", ['ends_on' => asgToday(), 'reason' => 'again'])->assertStatus(422)->assertJsonValidationErrors('ends_on');
});

it('keeps maintenance when ending, and a later change to available goes to available', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'AS10', 'maintenance');
    $d = asgDriver($b, '255700000112');
    $a = asgRaw($b, $v, $d);
    fltActAs($b, ['fleet.view', 'fleet.manage', 'assignments.manage']);

    $this->postJson("/api/v1/assignments/{$a->id}/end", ['ends_on' => asgToday(), 'reason' => 'Driver quit'])->assertOk();
    expect(asgStatus($b, $v))->toBe('maintenance')->and(asgHistory($b, $v))->toBe([]);

    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'available'])->assertOk();
    expect(asgStatus($b, $v))->toBe('available');
});

it('lists latest first with filters', function () {
    $b = fltBusiness();
    $t = fltType($b);
    $v1 = fltVehicle($b, $t, 'AS11A');
    $v2 = fltVehicle($b, $t, 'AS11B', 'assigned');
    $d1 = asgDriver($b, '255700000113');
    $d2 = asgDriver($b, '255700000114');
    $old = asgRaw($b, $v1, $d1, '2026-01-01');
    BusinessContext::run($b, fn () => $old->update(['ends_on' => '2026-02-01', 'end_reason' => 'x']));
    $open = asgRaw($b, $v2, $d2, '2026-03-01');
    fltActAs($b, ['fleet.view', 'assignments.manage']);

    $ids = fn ($qs) => collect($this->getJson('/api/v1/assignments'.$qs)->assertOk()->json('data'))->pluck('id')->all();
    expect($ids(''))->toBe([$open->id, $old->id])
        ->and($ids('?open=1'))->toBe([$open->id])
        ->and($ids('?open=0'))->toBe([$old->id])
        ->and($ids("?vehicle_id={$v1->id}"))->toBe([$old->id])
        ->and($ids("?driver_id={$d2->id}"))->toBe([$open->id]);
});

it('gates reads on fleet.view and writes on assignments.manage', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'AS12');
    $d = asgDriver($b, '255700000115');

    fltActAs($b, ['fleet.view']);
    $this->getJson('/api/v1/assignments')->assertOk();
    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => asgToday()])->assertForbidden();

    fltActAs($b, ['assignments.manage']);
    $this->getJson('/api/v1/assignments')->assertForbidden();
});

it('does not see another business vehicle or driver', function () {
    $mine = fltBusiness();
    $other = fltBusiness();
    $ov = fltVehicle($other, fltType($other), 'AS13');
    $od = asgDriver($other, '255700000116');
    fltActAs($mine, ['fleet.view', 'assignments.manage']);

    $this->postJson('/api/v1/assignments', ['vehicle_id' => $ov->id, 'driver_id' => $od->id, 'starts_on' => asgToday()])
        ->assertStatus(422)->assertJsonValidationErrors(['vehicle_id', 'driver_id']);
});

it('refuses an end reason longer than the column allows', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'AS9', 'assigned');
    $a = asgRaw($b, $v, asgDriver($b, '255700000199'), '2026-01-01');
    fltActAs($b, ['fleet.view', 'assignments.manage']);

    $this->postJson("/api/v1/assignments/{$a->id}/end", ['ends_on' => asgToday(), 'reason' => str_repeat('a', 256)])
        ->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/assignments/{$a->id}/end", ['ends_on' => asgToday(), 'reason' => str_repeat('a', 255)])->assertOk();
});

// --- Handover condition and mileage (FR-05, 17 Dec 2026) --------------------

it('records mileage and condition at handover and at return', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'ASH1');
    $d = asgDriver($b, '255700000301');
    fltActAs($b, ['fleet.view', 'assignments.manage']);

    $id = $this->postJson('/api/v1/assignments', [
        'vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => asgToday(),
        'start_mileage' => 12500, 'start_condition' => 'Good. Small scratch on the left mirror.',
    ])->assertCreated()
        ->assertJsonPath('data.start_mileage', 12500)
        ->assertJsonPath('data.start_condition', 'Good. Small scratch on the left mirror.')
        ->assertJsonPath('data.end_mileage', null)
        ->json('data.id');

    $this->postJson("/api/v1/assignments/{$id}/end", ['ends_on' => asgToday(), 'reason' => 'Returned', 'end_mileage' => 12499])
        ->assertUnprocessable()->assertJsonValidationErrors('end_mileage');

    $this->postJson("/api/v1/assignments/{$id}/end", ['ends_on' => asgToday(), 'reason' => 'Returned', 'end_mileage' => 13800, 'end_condition' => 'Front tyre worn.'])
        ->assertOk()
        ->assertJsonPath('data.end_mileage', 13800)
        ->assertJsonPath('data.end_condition', 'Front tyre worn.')
        ->assertJsonPath('data.start_mileage', 12500);

    $this->getJson("/api/v1/assignments?vehicle_id={$v->id}")->assertOk()
        ->assertJsonPath('data.0.start_mileage', 12500)->assertJsonPath('data.0.end_mileage', 13800);
});

it('keeps handover details optional and validates them', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'ASH2');
    $d = asgDriver($b, '255700000302');
    fltActAs($b, ['fleet.view', 'assignments.manage']);

    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => asgToday(), 'start_mileage' => -1])
        ->assertUnprocessable()->assertJsonValidationErrors('start_mileage');
    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => asgToday(), 'start_condition' => str_repeat('x', 1001)])
        ->assertUnprocessable()->assertJsonValidationErrors('start_condition');

    $id = $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => asgToday()])
        ->assertCreated()->assertJsonPath('data.start_mileage', null)->json('data.id');
    // Without a handover reading, any return reading is accepted.
    $this->postJson("/api/v1/assignments/{$id}/end", ['ends_on' => asgToday(), 'reason' => 'Returned', 'end_mileage' => 5])
        ->assertOk()->assertJsonPath('data.end_mileage', 5);
});
