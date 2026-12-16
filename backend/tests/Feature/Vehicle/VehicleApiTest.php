<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\FleetDocument;
use App\Models\Plan;
use App\Models\Role;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Models\VehicleType;
use App\Support\BusinessContext;
use App\Support\BusinessDefaults;
use App\Support\Permissions;
use App\Support\PlateNumber;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/* Vehicle V1, Task 6: vehicle types and vehicles API. */

require_once __DIR__.'/fleet_helpers.php';

it('normalises plate numbers', function () {
    expect(PlateNumber::normalize(" mc 123\tabc "))->toBe('MC123ABC');
});

it('creates a vehicle as available with a status history row', function () {
    $b = fltBusiness();
    $type = fltType($b);
    fltActAs($b);

    $res = $this->postJson('/api/v1/vehicles', fltPayload($type, ['year' => 2020, 'chassis_number' => ' CH1 ']))->assertCreated();
    $res->assertJsonPath('data.plate_number', 'MC123ABC')->assertJsonPath('data.status', 'available')
        ->assertJsonPath('data.chassis_number', 'CH1')->assertJsonPath('data.type.name', 'Motorcycle')
        ->assertJsonPath('data.status_changes.0.from_status', null)->assertJsonPath('data.status_changes.0.to_status', 'available');
});

it('treats differently typed plates as one vehicle', function (string $second) {
    $b = fltBusiness();
    $type = fltType($b);
    fltActAs($b);

    $this->postJson('/api/v1/vehicles', fltPayload($type, ['plate_number' => 'mc 123 abc']))->assertCreated();
    $this->postJson('/api/v1/vehicles', fltPayload($type, ['plate_number' => $second, 'make' => 'Other']))
        ->assertStatus(422)->assertJsonPath('errors.plate_number.0', 'A vehicle with this plate number already exists.');
})->with(['MC123ABC', 'Mc 123ABC']);

it('rejects duplicate chassis and engine numbers with a field message', function () {
    $b = fltBusiness();
    $type = fltType($b);
    fltActAs($b);

    $this->postJson('/api/v1/vehicles', fltPayload($type, ['chassis_number' => 'C1', 'engine_number' => 'E1']))->assertCreated();
    $this->postJson('/api/v1/vehicles', fltPayload($type, ['plate_number' => 'T1', 'chassis_number' => 'C1']))
        ->assertStatus(422)->assertJsonPath('errors.chassis_number.0', 'A vehicle with this chassis number already exists.');
    $this->postJson('/api/v1/vehicles', fltPayload($type, ['plate_number' => 'T2', 'engine_number' => 'E1']))
        ->assertStatus(422)->assertJsonPath('errors.engine_number.0', 'A vehicle with this engine number already exists.');
});

it('maps a unique-index violation raised at insert time to the field message', function () {
    $b = fltBusiness();
    $type = fltType($b);
    fltActAs($b);
    fltVehicle($b, $type, 'RACE1');

    // Hide the existing row from the validation lookup only (RLS still sees it at insert).
    Vehicle::addGlobalScope('hide_for_validation', fn ($q) => $q->whereRaw('1 = 0'));
    try {
        $this->postJson('/api/v1/vehicles', fltPayload($type, ['plate_number' => 'RACE1']))
            ->assertStatus(422)->assertJsonPath('errors.plate_number.0', 'A vehicle with this plate number already exists.');
    } finally {
        // Scopes are static on the class; reset them for the rest of the run.
        (new ReflectionProperty(Illuminate\Database\Eloquent\Model::class, 'globalScopes'))->setValue(null, array_replace(
            (new ReflectionProperty(Illuminate\Database\Eloquent\Model::class, 'globalScopes'))->getValue(),
            [Vehicle::class => array_diff_key((new ReflectionProperty(Illuminate\Database\Eloquent\Model::class, 'globalScopes'))->getValue()[Vehicle::class] ?? [], ['hide_for_validation' => 1])],
        ));
    }
});

it('lets a disposed vehicle plate be added again', function () {
    $b = fltBusiness();
    $type = fltType($b);
    fltActAs($b);
    fltVehicle($b, $type, 'MC123ABC', 'disposed');

    $this->postJson('/api/v1/vehicles', fltPayload($type))->assertCreated();
});

it('refuses a create over the plan limit with the exact message', function () {
    $b = fltBusiness('veh_micro');
    $type = fltType($b);
    fltVehicle($b, $type, 'A1');
    fltVehicle($b, $type, 'A2');
    fltVehicle($b, $type, 'A3', 'stolen');
    fltActAs($b);

    $this->postJson('/api/v1/vehicles', fltPayload($type, ['plate_number' => 'A4']))
        ->assertStatus(422)->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('message', 'Your plan allows 2 vehicles. Contact Biashara Kidigit to add more.');
    expect(BusinessContext::run($b, fn () => Vehicle::count()))->toBe(3);
});

it('recounts after the previous create: only one of two last-slot creates succeeds', function () {
    $b = fltBusiness('veh_micro');
    $type = fltType($b);
    fltVehicle($b, $type, 'A1');
    fltActAs($b);

    $this->postJson('/api/v1/vehicles', fltPayload($type, ['plate_number' => 'B1']))->assertCreated();
    $this->postJson('/api/v1/vehicles', fltPayload($type, ['plate_number' => 'B2']))->assertStatus(422)->assertJsonPath('code', 'plan_limit_reached');
});

it('holds the business row lock while a limited create runs', function () {
    // lock() serialises two creates: a second connection cannot take the same row lock until commit.
    $b = Business::withoutGlobalScopes()->orderBy('id')->first();
    $e = App\Support\Subscription\Entitlements::for($b);
    $owner = DB::connection('pgsql_owner');

    DB::transaction(function () use ($e, $b) {
        $e->lock();
        $other = DB::connection('pgsql_owner');
        $other->beginTransaction();
        try {
            $other->selectOne('SELECT id FROM businesses WHERE id = ? FOR NO KEY UPDATE NOWAIT', [$b->id]);
            $this->fail('the second lock should not be granted');
        } catch (Illuminate\Database\QueryException $ex) {
            expect($ex->getCode())->toBe('55P03');
        } finally {
            $other->rollBack();
        }
    });
    expect($owner->selectOne('SELECT 1 AS x')->x)->toBe(1);
});

it('refuses a type that is inactive or unknown', function () {
    $b = fltBusiness();
    $inactive = fltType($b, 'Old', false);
    fltActAs($b);

    $this->postJson('/api/v1/vehicles', fltPayload($inactive))->assertStatus(422)->assertJsonValidationErrors('vehicle_type_id');
    $this->postJson('/api/v1/vehicles', ['vehicle_type_id' => 999999999, 'plate_number' => 'ZZ'])->assertStatus(422)->assertJsonValidationErrors('vehicle_type_id');
});

it('edits fields but not status, and keeps own plate editable', function () {
    $b = fltBusiness();
    $type = fltType($b);
    $v = fltVehicle($b, $type, 'MC123ABC');
    fltActAs($b);

    $this->putJson("/api/v1/vehicles/{$v->id}", fltPayload($type, ['plate_number' => 'mc 123 abc', 'make' => 'Yamaha', 'status' => 'stolen']))
        ->assertOk()->assertJsonPath('data.make', 'Yamaha')->assertJsonPath('data.status', 'available');
});

it('lists, filters, searches and shows a vehicle with current driver and history', function () {
    $b = fltBusiness();
    $moto = fltType($b);
    $bajaj = fltType($b, 'Bajaj');
    $v1 = fltVehicle($b, $moto, 'MC111AAA');
    fltVehicle($b, $bajaj, 'MC222BBB', 'maintenance');
    $driver = BusinessContext::run($b, fn () => Driver::create(['full_name' => 'Juma', 'phone' => '255700000001']));
    BusinessContext::run($b, fn () => VehicleAssignment::create(['vehicle_id' => $v1->id, 'driver_id' => $driver->id, 'starts_on' => '2026-01-01']));
    fltActAs($b);

    $list = $this->getJson('/api/v1/vehicles')->assertOk();
    expect($list->json('data'))->toHaveCount(2)
        ->and($list->json('data.0.current_driver'))->toBe(['id' => $driver->id, 'full_name' => 'Juma'])
        ->and($list->json('data.0.type'))->toBe(['id' => $moto->id, 'name' => 'Motorcycle']);

    expect($this->getJson('/api/v1/vehicles?type_id='.$bajaj->id)->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/v1/vehicles?status=maintenance')->json('data.0.plate_number'))->toBe('MC222BBB')
        ->and($this->getJson('/api/v1/vehicles?search=mc 111')->json('data'))->toHaveCount(1);

    $show = $this->getJson("/api/v1/vehicles/{$v1->id}")->assertOk();
    expect($show->json('data.assignments.0.driver.full_name'))->toBe('Juma')
        ->and($show->json('data.assignments.0.ends_on'))->toBeNull();
});

it('summarises by status with vehicles without a driver and the limit', function () {
    $b = fltBusiness('veh_micro');
    $type = fltType($b);
    $v1 = fltVehicle($b, $type, 'S1');
    fltVehicle($b, $type, 'S2', 'maintenance');
    fltVehicle($b, $type, 'S3', 'stolen');
    $driver = BusinessContext::run($b, fn () => Driver::create(['full_name' => 'J', 'phone' => '255700000002']));
    BusinessContext::run($b, fn () => VehicleAssignment::create(['vehicle_id' => $v1->id, 'driver_id' => $driver->id, 'starts_on' => '2026-01-01']));
    BusinessContext::run($b, fn () => $v1->update(['status' => 'assigned']));
    fltActAs($b);

    $this->getJson('/api/v1/vehicles/summary')->assertOk()->assertExactJson(['data' => [
        'by_status' => ['available' => 0, 'assigned' => 1, 'maintenance' => 1, 'accident' => 0, 'stolen' => 1, 'disposed' => 0, 'transferred' => 0],
        'without_driver' => 1,
        'limit' => ['max' => 2, 'used' => 2],
        'rent' => ['total_arrears' => 0, 'arrears_from_ended' => 0, 'drivers_behind' => 0],
        'reminders_due' => 0,
    ]]);
});

it('refuses to delete a vehicle with assignment history, and deletes a never-assigned one with its documents', function () {
    $b = fltBusiness();
    $type = fltType($b);
    $used = fltVehicle($b, $type, 'D1');
    $fresh = fltVehicle($b, $type, 'D2');
    $driver = BusinessContext::run($b, fn () => Driver::create(['full_name' => 'J', 'phone' => '255700000003']));
    BusinessContext::run($b, fn () => VehicleAssignment::create(['vehicle_id' => $used->id, 'driver_id' => $driver->id, 'starts_on' => '2026-01-01', 'ends_on' => '2026-01-02']));
    BusinessContext::run($b, fn () => FleetDocument::create(['owner_type' => 'vehicle', 'owner_id' => $fresh->id, 'kind' => 'photo', 'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size_bytes' => 10, 'path' => 'p/'.uniqid()]));
    fltActAs($b);

    $this->deleteJson("/api/v1/vehicles/{$used->id}")->assertStatus(422)->assertJsonPath('code', 'vehicle_has_history');
    $this->deleteJson("/api/v1/vehicles/{$fresh->id}")->assertNoContent();
    expect(BusinessContext::run($b, fn () => [Vehicle::count(), FleetDocument::count()]))->toBe([1, 0]);
});

it('manages vehicle types: unique name, rename, deactivate, delete only when unused', function () {
    $b = fltBusiness();
    fltActAs($b);

    $id = $this->postJson('/api/v1/vehicle-types', ['name' => 'Truck'])->assertCreated()->assertJsonPath('data.is_active', true)->json('data.id');
    $this->postJson('/api/v1/vehicle-types', ['name' => 'truck'])->assertStatus(422)->assertJsonValidationErrors('name');
    $this->putJson("/api/v1/vehicle-types/{$id}", ['name' => 'Lorry', 'is_active' => false])->assertOk()
        ->assertJsonPath('data.name', 'Lorry')->assertJsonPath('data.is_active', false);
    expect(array_column($this->getJson('/api/v1/vehicle-types')->json('data'), 'name'))->toContain('Lorry');

    BusinessContext::run($b, fn () => Vehicle::create(['vehicle_type_id' => $id, 'plate_number' => 'T1', 'status' => 'available']));
    $this->deleteJson("/api/v1/vehicle-types/{$id}")->assertStatus(422)->assertJsonPath('code', 'vehicle_type_in_use');

    $other = $this->postJson('/api/v1/vehicle-types', ['name' => 'Spare'])->json('data.id');
    $this->deleteJson("/api/v1/vehicle-types/{$other}")->assertNoContent();
});

it('lets fleet.view read but refuses writes without fleet.manage', function () {
    $b = fltBusiness();
    $type = fltType($b);
    $v = fltVehicle($b, $type, 'P1');
    fltActAs($b, ['fleet.view']);

    $this->getJson('/api/v1/vehicles')->assertOk();
    $this->getJson('/api/v1/vehicles/summary')->assertOk();
    $this->getJson("/api/v1/vehicles/{$v->id}")->assertOk();
    $this->getJson('/api/v1/vehicle-types')->assertOk();
    $this->postJson('/api/v1/vehicles', fltPayload($type))->assertForbidden()->assertJsonPath('code', 'permission_denied');
    $this->putJson("/api/v1/vehicles/{$v->id}", fltPayload($type))->assertForbidden();
    $this->deleteJson("/api/v1/vehicles/{$v->id}")->assertForbidden();
    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'maintenance'])->assertForbidden();
    $this->postJson('/api/v1/vehicle-types', ['name' => 'X'])->assertForbidden();
});

it('hides another business vehicle (404)', function () {
    $mine = fltBusiness();
    $theirs = fltBusiness();
    $v = fltVehicle($theirs, fltType($theirs), 'OTHER1');
    fltActAs($mine);

    $this->getJson("/api/v1/vehicles/{$v->id}")->assertNotFound();
    $this->deleteJson("/api/v1/vehicles/{$v->id}")->assertNotFound();
});

it('lets a vehicle type be deactivated with is_active alone', function () {
    $b = fltBusiness();
    fltActAs($b);

    $id = $this->postJson('/api/v1/vehicle-types', ['name' => 'Trike'])->assertCreated()->json('data.id');
    $this->putJson("/api/v1/vehicle-types/{$id}", ['is_active' => false])->assertOk()
        ->assertJsonPath('data.name', 'Trike')->assertJsonPath('data.is_active', false);
    $this->putJson("/api/v1/vehicle-types/{$id}", ['name' => ''])->assertStatus(422)->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/vehicle-types', ['is_active' => true])->assertStatus(422)->assertJsonValidationErrors('name');
});
