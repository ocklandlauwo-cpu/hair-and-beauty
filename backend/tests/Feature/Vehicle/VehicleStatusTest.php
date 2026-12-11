<?php

use App\Models\Driver;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Models\VehicleStatusChange;
use App\Support\BusinessContext;

/* Vehicle V1, Task 6: manual status changes, their rules and history. */

require_once __DIR__.'/fleet_helpers.php';

function fltOpen(App\Models\Business $b, Vehicle $v, string $phone): VehicleAssignment
{
    return BusinessContext::run($b, function () use ($v, $phone) {
        $d = Driver::create(['full_name' => 'Driver '.$phone, 'phone' => $phone]);

        return VehicleAssignment::create(['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => '2026-01-01']);
    });
}

function fltStatusOf(App\Models\Business $b, Vehicle $v): string
{
    return BusinessContext::run($b, fn () => Vehicle::find($v->id)->status);
}

it('changes status, writes history with reason and author', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'ST1');
    $user = fltActAs($b);

    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'maintenance', 'reason' => 'Brakes'])
        ->assertOk()->assertJsonPath('data.status', 'maintenance');

    $row = BusinessContext::run($b, fn () => VehicleStatusChange::where('vehicle_id', $v->id)->first());
    expect([$row->from_status, $row->to_status, $row->reason, $row->changed_by])->toBe(['available', 'maintenance', 'Brakes', $user->id]);
});

it('refuses assigned, unknown and unchanged statuses', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'ST2');
    fltActAs($b);

    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'assigned'])->assertStatus(422)->assertJsonValidationErrors('status');
    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'flying'])->assertStatus(422)->assertJsonValidationErrors('status');
    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'available'])->assertStatus(422)->assertJsonValidationErrors('status');
    expect(BusinessContext::run($b, fn () => VehicleStatusChange::where('vehicle_id', $v->id)->count()))->toBe(0);
});

it('refuses available while an assignment is open (assigned vehicle)', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'ST3', 'assigned');
    fltOpen($b, $v, '255700000011');
    fltActAs($b);

    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'available'])
        ->assertStatus(422)->assertJsonPath('errors.status.0', "End the driver's assignment first.");
    expect(fltStatusOf($b, $v))->toBe('assigned');
});

it('keeps the assignment open for maintenance and returns to assigned afterwards', function (string $repair) {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'ST4', 'assigned');
    $a = fltOpen($b, $v, '255700000012');
    fltActAs($b);

    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => $repair])->assertOk();
    expect(BusinessContext::run($b, fn () => VehicleAssignment::find($a->id)->ends_on))->toBeNull();

    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'available'])->assertOk()->assertJsonPath('data.status', 'assigned');
    $changes = BusinessContext::run($b, fn () => VehicleStatusChange::where('vehicle_id', $v->id)->orderBy('id')->get()->map(fn ($c) => "{$c->from_status}>{$c->to_status}")->all());
    expect($changes)->toBe(["assigned>{$repair}", "{$repair}>assigned"]);
})->with(['maintenance', 'accident']);

it('returns to available from maintenance when no assignment is open', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'ST5', 'maintenance');
    fltActAs($b);

    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'available'])->assertOk()->assertJsonPath('data.status', 'available');
});

it('ends the open assignment when a vehicle is stolen or disposed', function (string $to) {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'ST6', 'assigned');
    $a = fltOpen($b, $v, '255700000013');
    $user = fltActAs($b);

    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => $to])->assertOk()->assertJsonPath('data.status', $to);

    $a = BusinessContext::run($b, fn () => VehicleAssignment::find($a->id));
    expect($a->ends_on->toDateString())->toBe(now('Africa/Dar_es_Salaam')->toDateString())
        ->and($a->end_reason)->toBe($to)->and($a->ended_by)->toBe($user->id);
})->with(['stolen', 'disposed']);

it('ends the assignment from maintenance too, when the vehicle is then stolen', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'ST7', 'maintenance');
    $a = fltOpen($b, $v, '255700000014');
    fltActAs($b);

    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'stolen'])->assertOk();
    expect(BusinessContext::run($b, fn () => VehicleAssignment::find($a->id)->end_reason))->toBe('stolen');
});

it('checks the plan limit when a stolen or disposed vehicle comes back, but not when it leaves', function () {
    $b = fltBusiness('veh_micro');
    $type = fltType($b);
    $stolen = fltVehicle($b, $type, 'L1', 'stolen');
    fltVehicle($b, $type, 'L2');
    fltVehicle($b, $type, 'L3');
    fltActAs($b);

    $this->postJson("/api/v1/vehicles/{$stolen->id}/status", ['status' => 'available'])
        ->assertStatus(422)->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('message', 'Your plan allows 2 vehicles. Contact Biashara Kidigit to add more.');
    expect(fltStatusOf($b, $stolen))->toBe('stolen');

    // stolen -> disposed does not count; an available one -> stolen frees a slot, then the other may return.
    $this->postJson("/api/v1/vehicles/{$stolen->id}/status", ['status' => 'disposed'])->assertOk();
    $l2 = BusinessContext::run($b, fn () => Vehicle::where('plate_number', 'L2')->first());
    $this->postJson("/api/v1/vehicles/{$l2->id}/status", ['status' => 'stolen'])->assertOk();
    $this->postJson("/api/v1/vehicles/{$stolen->id}/status", ['status' => 'available'])->assertOk();
});

it('answers 422, not 500, when a disposed vehicle returns onto a plate now in use', function () {
    $b = fltBusiness();
    $type = fltType($b);
    $old = fltVehicle($b, $type, 'DUP1', 'disposed');
    fltVehicle($b, $type, 'DUP1');
    fltActAs($b);

    $this->postJson("/api/v1/vehicles/{$old->id}/status", ['status' => 'available'])
        ->assertStatus(422)->assertJsonPath('errors.plate_number.0', 'A vehicle with this plate number already exists.');
});

it('refuses a status change for another business vehicle', function () {
    $mine = fltBusiness();
    $theirs = fltBusiness();
    $v = fltVehicle($theirs, fltType($theirs), 'X1');
    fltActAs($mine);

    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'maintenance'])->assertNotFound();
});
