<?php

use App\Models\Driver;
use App\Models\FleetDocument;
use App\Models\Guarantor;
use App\Models\VehicleAssignment;
use App\Support\BusinessContext;

/* Vehicle V1, Task 7: drivers and guarantors API. */

require_once __DIR__.'/fleet_helpers.php';

function drvMake(App\Models\Business $b, string $phone, array $over = []): Driver
{
    return BusinessContext::run($b, fn () => Driver::create(array_merge(['full_name' => 'Juma', 'phone' => $phone, 'status' => 'active'], $over)));
}

function drvAssign(App\Models\Business $b, Driver $d, string $plate = 'DRV1'): VehicleAssignment
{
    $v = fltVehicle($b, fltType($b), $plate, 'assigned');

    return BusinessContext::run($b, fn () => VehicleAssignment::create(['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => now()->toDateString()]));
}

it('creates a driver with a normalised phone and edits it', function () {
    $b = fltBusiness();
    fltActAs($b);

    $res = $this->postJson('/api/v1/drivers', ['full_name' => 'Juma Ali', 'phone' => '0758 997 097', 'national_id' => '1990-1'])->assertCreated();
    $res->assertJsonPath('data.phone', '255758997097')->assertJsonPath('data.status', 'active')->assertJsonPath('data.guarantors', [])->assertJsonPath('data.assignments', []);
    $id = $res->json('data.id');

    $this->putJson("/api/v1/drivers/{$id}", ['full_name' => 'Juma A.', 'phone' => '+255758997097', 'national_id' => '1990-1', 'status' => 'active', 'licence_expiry' => '2030-01-01'])
        ->assertOk()->assertJsonPath('data.full_name', 'Juma A.')->assertJsonPath('data.licence_expiry', '2030-01-01');
});

it('requires a valid phone', function (?string $phone) {
    $b = fltBusiness();
    fltActAs($b);
    $body = ['full_name' => 'X'];
    if ($phone !== null) {
        $body['phone'] = $phone;
    }
    $this->postJson('/api/v1/drivers', $body)->assertStatus(422)->assertJsonValidationErrors('phone');
})->with([[null], ['abc'], ['123']]);

it('refuses a duplicate phone in any format and links the existing driver', function (string $second) {
    $b = fltBusiness();
    fltActAs($b);
    $first = $this->postJson('/api/v1/drivers', ['full_name' => 'A', 'phone' => '0758 997 097'])->assertCreated()->json('data.id');

    $this->postJson('/api/v1/drivers', ['full_name' => 'B', 'phone' => $second])
        ->assertStatus(422)->assertJsonPath('errors.phone.0', 'A driver with this phone number already exists.')->assertJsonPath('existing_driver_id', $first);
})->with(['+255758997097', '255758997097', '0758-997-097']);

it('refuses a duplicate NIDA and links the existing driver', function () {
    $b = fltBusiness();
    fltActAs($b);
    $first = $this->postJson('/api/v1/drivers', ['full_name' => 'A', 'phone' => '0758997097', 'national_id' => 'N-1'])->assertCreated()->json('data.id');

    $this->postJson('/api/v1/drivers', ['full_name' => 'B', 'phone' => '0758997098', 'national_id' => 'N-1'])
        ->assertStatus(422)->assertJsonPath('errors.national_id.0', 'A driver with this NIDA number already exists.')->assertJsonPath('existing_driver_id', $first);
});

it('allows several drivers without a NIDA and lets an edit keep its own phone', function () {
    $b = fltBusiness();
    fltActAs($b);
    $a = $this->postJson('/api/v1/drivers', ['full_name' => 'A', 'phone' => '0758997097'])->assertCreated()->json('data.id');
    $this->postJson('/api/v1/drivers', ['full_name' => 'B', 'phone' => '0758997098'])->assertCreated();
    $this->putJson("/api/v1/drivers/{$a}", ['full_name' => 'A2', 'phone' => '0758997097'])->assertOk();
});

it('maps an insert-time unique violation to the field message', function () {
    $b = fltBusiness();
    fltActAs($b);
    $first = drvMake($b, '255758997097');

    // Hide the existing row from the validation lookup only (RLS still sees it at insert).
    Driver::addGlobalScope('hide_for_validation', fn ($q) => $q->whereRaw('1 = 0'));
    try {
        $this->postJson('/api/v1/drivers', ['full_name' => 'B', 'phone' => '0758997097'])
            ->assertStatus(422)->assertJsonPath('errors.phone.0', 'A driver with this phone number already exists.')->assertJsonStructure(['existing_driver_id']); // id lookup is hidden by the test scope
    } finally {
        $r = new ReflectionProperty(Illuminate\Database\Eloquent\Model::class, 'globalScopes');
        $all = $r->getValue();
        unset($all[Driver::class]['hide_for_validation']);
        $r->setValue(null, $all);
    }
});

it('reactivates an inactive driver', function () {
    $b = fltBusiness();
    fltActAs($b);
    $d = drvMake($b, '255758997097', ['status' => 'inactive']);

    $this->putJson("/api/v1/drivers/{$d->id}", ['full_name' => 'Juma', 'phone' => '0758997097', 'status' => 'active'])
        ->assertOk()->assertJsonPath('data.status', 'active');
});

it('blocks inactive/blacklisted while a vehicle is assigned', function (string $status) {
    $b = fltBusiness();
    fltActAs($b);
    $d = drvMake($b, '255758997097');
    drvAssign($b, $d);

    $this->putJson("/api/v1/drivers/{$d->id}", ['full_name' => 'Juma', 'phone' => '0758997097', 'status' => $status])
        ->assertStatus(422)->assertJsonPath('errors.status.0', "End the driver's assignment first.");
    expect(BusinessContext::run($b, fn () => Driver::find($d->id)->status))->toBe('active');
})->with(['inactive', 'blacklisted']);

it('lists with search, status filter and current vehicle', function () {
    $b = fltBusiness();
    fltActAs($b);
    $d = drvMake($b, '255758997097', ['full_name' => '100%_Juma']);
    drvMake($b, '255758997098', ['full_name' => 'Asha', 'status' => 'inactive']);
    drvAssign($b, $d, 'LST1');

    $this->getJson('/api/v1/drivers')->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson('/api/v1/drivers?status=inactive')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.full_name', 'Asha');
    $this->getJson('/api/v1/drivers?search=0758997097')->assertJsonPath('meta.total', 1); // local format finds the stored 255...
    $this->getJson('/api/v1/drivers?search=758997097')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.current_vehicle.plate_number', 'LST1');
    $this->getJson('/api/v1/drivers?search='.urlencode('%'))->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/drivers?search='.urlencode('_'))->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/drivers?search=juma')->assertJsonPath('meta.total', 1);
});

it('shows a driver with guarantors and assignments', function () {
    $b = fltBusiness();
    fltActAs($b);
    $d = drvMake($b, '255758997097');
    drvAssign($b, $d, 'SHW1');
    BusinessContext::run($b, fn () => Guarantor::create(['driver_id' => $d->id, 'full_name' => 'G', 'phone' => '255700000001']));

    $this->getJson("/api/v1/drivers/{$d->id}")->assertOk()
        ->assertJsonPath('data.guarantors.0.full_name', 'G')->assertJsonPath('data.assignments.0.vehicle.plate_number', 'SHW1')
        ->assertJsonPath('data.current_vehicle.plate_number', 'SHW1');
});

it('refuses to delete a driver with assignment history', function () {
    $b = fltBusiness();
    fltActAs($b);
    $d = drvMake($b, '255758997097');
    $a = drvAssign($b, $d);
    BusinessContext::run($b, fn () => $a->update(['ends_on' => now()->toDateString()]));

    $this->deleteJson("/api/v1/drivers/{$d->id}")->assertStatus(422)->assertJsonPath('code', 'driver_has_history');
    expect(BusinessContext::run($b, fn () => Driver::find($d->id)))->not->toBeNull();
});

it('deletes a never-assigned driver with guarantors and documents', function () {
    $b = fltBusiness();
    fltActAs($b);
    $d = drvMake($b, '255758997097');
    $g = BusinessContext::run($b, fn () => Guarantor::create(['driver_id' => $d->id, 'full_name' => 'G', 'phone' => '255700000001']));
    $doc = fn (string $t, int $id) => BusinessContext::run($b, fn () => FleetDocument::create(['owner_type' => $t, 'owner_id' => $id, 'kind' => 'other', 'original_name' => 'a.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1, 'path' => 'x/'.uniqid()]));
    $dd = $doc('driver', $d->id);
    $gd = $doc('guarantor', $g->id);

    $this->deleteJson("/api/v1/drivers/{$d->id}")->assertNoContent();
    BusinessContext::run($b, function () use ($d, $g, $dd, $gd) {
        expect(Driver::find($d->id))->toBeNull()->and(Guarantor::find($g->id))->toBeNull()
            ->and(FleetDocument::find($dd->id))->toBeNull()->and(FleetDocument::find($gd->id))->toBeNull();
    });
});

it('does the guarantor CRUD', function () {
    $b = fltBusiness();
    fltActAs($b);
    $d = drvMake($b, '255758997097');

    $id = $this->postJson("/api/v1/drivers/{$d->id}/guarantors", ['full_name' => 'Mama', 'phone' => '0712 345 678', 'relationship' => 'Mother'])
        ->assertCreated()->assertJsonPath('data.phone', '255712345678')->json('data.id');
    $this->putJson("/api/v1/guarantors/{$id}", ['full_name' => 'Mama J', 'phone' => '0712345678'])->assertOk()->assertJsonPath('data.full_name', 'Mama J');
    $this->postJson("/api/v1/drivers/{$d->id}/guarantors", ['full_name' => 'X'])->assertStatus(422)->assertJsonValidationErrors('phone');

    $doc = BusinessContext::run($b, fn () => FleetDocument::create(['owner_type' => 'guarantor', 'owner_id' => $id, 'kind' => 'other', 'original_name' => 'a.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1, 'path' => 'x/'.uniqid()]));
    $this->deleteJson("/api/v1/guarantors/{$id}")->assertNoContent();
    BusinessContext::run($b, fn () => expect(Guarantor::find($id))->toBeNull()->and(FleetDocument::find($doc->id))->toBeNull());
});

it('hides another business driver and guarantor (404)', function () {
    $mine = fltBusiness();
    $theirs = fltBusiness();
    $d = drvMake($theirs, '255758997097');
    $g = BusinessContext::run($theirs, fn () => Guarantor::create(['driver_id' => $d->id, 'full_name' => 'G', 'phone' => '255700000001']));
    fltActAs($mine);

    $this->getJson("/api/v1/drivers/{$d->id}")->assertNotFound();
    $this->putJson("/api/v1/drivers/{$d->id}", ['full_name' => 'x', 'phone' => '0711111111'])->assertNotFound();
    $this->deleteJson("/api/v1/drivers/{$d->id}")->assertNotFound();
    $this->postJson("/api/v1/drivers/{$d->id}/guarantors", ['full_name' => 'x', 'phone' => '0711111111'])->assertNotFound();
    $this->putJson("/api/v1/guarantors/{$g->id}", ['full_name' => 'x', 'phone' => '0711111111'])->assertNotFound();
    $this->deleteJson("/api/v1/guarantors/{$g->id}")->assertNotFound();
});

it('lets the same phone exist in two businesses', function () {
    $a = fltBusiness();
    $b = fltBusiness();
    drvMake($a, '255758997097');
    fltActAs($b);
    $this->postJson('/api/v1/drivers', ['full_name' => 'B', 'phone' => '0758997097'])->assertCreated();
});

it('lets fleet.view read but refuses writes without drivers.manage', function () {
    $b = fltBusiness();
    $d = drvMake($b, '255758997097');
    $g = BusinessContext::run($b, fn () => Guarantor::create(['driver_id' => $d->id, 'full_name' => 'G', 'phone' => '255700000001']));
    fltActAs($b, ['fleet.view']);

    $this->getJson('/api/v1/drivers')->assertOk();
    $this->getJson("/api/v1/drivers/{$d->id}")->assertOk();
    $body = ['full_name' => 'x', 'phone' => '0711111111'];
    $this->postJson('/api/v1/drivers', $body)->assertForbidden()->assertJsonPath('code', 'permission_denied');
    $this->putJson("/api/v1/drivers/{$d->id}", $body)->assertForbidden();
    $this->deleteJson("/api/v1/drivers/{$d->id}")->assertForbidden();
    $this->postJson("/api/v1/drivers/{$d->id}/guarantors", $body)->assertForbidden();
    $this->putJson("/api/v1/guarantors/{$g->id}", $body)->assertForbidden();
    $this->deleteJson("/api/v1/guarantors/{$g->id}")->assertForbidden();
});

it('refuses reads without fleet.view', function () {
    $b = fltBusiness();
    $d = drvMake($b, '255758997097');
    fltActAs($b, ['drivers.manage']);

    $this->getJson('/api/v1/drivers')->assertForbidden();
    $this->getJson("/api/v1/drivers/{$d->id}")->assertForbidden();
});

it('refuses a retail business', function () {
    $b = App\Models\Business::create(['name' => 'R', 'slug' => 'r-'.uniqid(), 'owner_name' => 'O', 'industry' => 'x', 'business_type' => 'retail', 'is_active' => true])->refresh();
    $u = BusinessContext::run($b, fn () => App\Models\User::factory()->admin()->create(['business_id' => $b->id]));
    app('auth')->forgetGuards();
    Laravel\Sanctum\Sanctum::actingAs($u);
    $this->getJson('/api/v1/drivers')->assertForbidden()->assertJsonPath('code', 'business_type_mismatch');
});
