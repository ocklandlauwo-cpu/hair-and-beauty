<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\FleetReminder;
use App\Models\RentalAgreement;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Services\Fleet\AssignmentService;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/* Vehicle V5: vehicle expenses, incidents and expiry reminders. */

require_once __DIR__.'/fleet_helpers.php';

function v5Date(int $offsetDays): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->addDays($offsetDays)->toDateString();
}

/** A vehicle with an assigned driver (and an active rent agreement) started $ago days ago. */
function v5Assigned(string $plate, int $ago = 5): array
{
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), $plate);
    $admin = BusinessContext::run($b, fn () => User::factory()->admin()->create(['business_id' => $b->id]));
    $d = BusinessContext::run($b, function () use ($v, $plate, $ago, $admin) {
        $d = Driver::create(['full_name' => 'Driver '.$plate, 'phone' => '0712 345 678', 'licence_expiry' => v5Date(10)]);
        $a = app(AssignmentService::class)->assign($v, $d, Carbon::parse(v5Date(-$ago), 'Africa/Dar_es_Salaam'), $admin);
        $ag = RentalAgreement::create([
            'vehicle_assignment_id' => $a->id, 'vehicle_id' => $v->id, 'driver_id' => $d->id,
            'starts_on' => v5Date(-$ago), 'status' => 'active', 'deposit_amount' => 0,
        ]);
        $ag->terms()->create(['effective_from' => v5Date(-$ago), 'frequency' => 'daily', 'amount' => 10000, 'grace_days' => 0]);

        return $d;
    });

    return [$b, $v, $d];
}

// ---------------------------------------------------------------- expenses

it('records expenses, defaults the driver for driver-borne ones and totals by category', function () {
    [$b, $v, $d] = v5Assigned('EX1');
    fltActAs($b);
    $body = fn (array $over) => array_merge(['vehicle_id' => $v->id, 'category' => 'repair', 'amount' => 50000, 'spent_on' => v5Date(-1), 'description' => 'Clutch plate'], $over);

    $this->postJson('/api/v1/vehicle-expenses', $body([]))->assertCreated()
        ->assertJsonPath('data.vehicle.plate_number', 'EX1')->assertJsonPath('data.borne_by', 'business')->assertJsonPath('data.driver', null);
    $this->postJson('/api/v1/vehicle-expenses', $body(['category' => 'fuel', 'amount' => 20000, 'borne_by' => 'driver', 'description' => 'Fuel']))
        ->assertCreated()->assertJsonPath('data.driver.id', $d->id);
    $voided = $this->postJson('/api/v1/vehicle-expenses', $body(['amount' => 1000, 'description' => 'Typo']))->json('data.id');
    $this->postJson('/api/v1/vehicle-expenses', ['category' => 'permit', 'amount' => 5000, 'spent_on' => v5Date(0), 'description' => 'Business licence'])
        ->assertCreated()->assertJsonPath('data.vehicle', null);

    $this->postJson("/api/v1/vehicle-expenses/{$voided}/void", [])->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/vehicle-expenses/{$voided}/void", ['reason' => 'Duplicate'])->assertOk()->assertJsonPath('data.void_reason', 'Duplicate');
    $this->postJson("/api/v1/vehicle-expenses/{$voided}/void", ['reason' => 'Again'])->assertStatus(422);

    $this->getJson('/api/v1/vehicle-expenses?vehicle_id='.$v->id)
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('totals.amount', 70000)
        ->assertJsonPath('totals.by_category.0', ['category' => 'repair', 'amount' => 50000, 'count' => 1])
        ->assertJsonPath('totals.by_category.1.category', 'fuel');
    $this->getJson('/api/v1/vehicle-expenses?include_voided=1')->assertJsonCount(4, 'data')->assertJsonPath('totals.amount', 75000);
    $this->getJson('/api/v1/vehicle-expenses?from='.v5Date(0).'&to='.v5Date(0))->assertJsonCount(1, 'data');
});

it('validates expenses and needs fleet.expenses', function () {
    [$b, $v] = v5Assigned('EX2');
    fltActAs($b);
    $this->postJson('/api/v1/vehicle-expenses', ['vehicle_id' => $v->id, 'category' => 'snacks', 'amount' => 0, 'spent_on' => v5Date(1), 'description' => ''])
        ->assertStatus(422)->assertJsonValidationErrors(['category', 'amount', 'spent_on', 'description']);
    $this->postJson('/api/v1/vehicle-expenses', ['vehicle_id' => 999999, 'category' => 'fuel', 'amount' => 1, 'spent_on' => v5Date(0), 'description' => 'x'])
        ->assertStatus(422)->assertJsonPath('errors.vehicle_id.0', 'The selected vehicle is invalid.');

    fltActAs($b, ['fleet.view']);
    $this->getJson('/api/v1/vehicle-expenses')->assertOk();
    $this->postJson('/api/v1/vehicle-expenses', ['category' => 'fuel', 'amount' => 1, 'spent_on' => v5Date(0), 'description' => 'x'])->assertForbidden();
});

// ---------------------------------------------------------------- incidents

it('records an incident with the driver of that day and can set the vehicle status', function () {
    [$b, $v, $d] = v5Assigned('IN1');
    fltActAs($b);

    $this->postJson('/api/v1/vehicle-incidents', ['vehicle_id' => $v->id, 'type' => 'accident', 'occurred_on' => v5Date(-1), 'description' => 'Hit a wall', 'location' => 'Mwenge', 'police_reference' => 'RB/123', 'estimated_loss' => 300000, 'set_vehicle_status' => true])
        ->assertCreated()
        ->assertJsonPath('data.driver.id', $d->id)
        ->assertJsonPath('data.vehicle.status', 'accident')
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.insurance_status', 'none');
    expect(BusinessContext::run($b, fn () => DB::table('vehicle_status_changes')->where('vehicle_id', $v->id)->latest('id')->value('reason')))->toBe('Incident: accident');

    // Before the assignment started: no driver.
    $this->postJson('/api/v1/vehicle-incidents', ['vehicle_id' => $v->id, 'type' => 'other', 'occurred_on' => v5Date(-30), 'description' => 'Old dent'])
        ->assertCreated()->assertJsonPath('data.driver', null);
});

it('ends the assignment and rent when a theft sets the vehicle stolen', function () {
    [$b, $v] = v5Assigned('IN2');
    fltActAs($b);
    $this->postJson('/api/v1/vehicle-incidents', ['vehicle_id' => $v->id, 'type' => 'theft', 'occurred_on' => v5Date(0), 'description' => 'Stolen at night', 'set_vehicle_status' => true])
        ->assertCreated()->assertJsonPath('data.vehicle.status', 'stolen');

    BusinessContext::run($b, function () use ($v) {
        expect(VehicleAssignment::where('vehicle_id', $v->id)->whereNull('ends_on')->exists())->toBeFalse()
            ->and(RentalAgreement::where('vehicle_id', $v->id)->value('status'))->toBe('ended');
    });
});

it('leaves the vehicle status alone unless asked, and fails whole when the status cannot change', function () {
    [$b, $v] = v5Assigned('IN3');
    fltActAs($b);
    $this->postJson('/api/v1/vehicle-incidents', ['vehicle_id' => $v->id, 'type' => 'breakdown', 'occurred_on' => v5Date(0), 'description' => 'Flat'])
        ->assertCreated()->assertJsonPath('data.vehicle.status', 'assigned');

    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'maintenance', 'reason' => 'x'])->assertSuccessful();
    $this->postJson('/api/v1/vehicle-incidents', ['vehicle_id' => $v->id, 'type' => 'breakdown', 'occurred_on' => v5Date(0), 'description' => 'Again', 'set_vehicle_status' => true])
        ->assertStatus(422)->assertJsonPath('errors.status.0', 'The vehicle is already maintenance.');
    expect(BusinessContext::run($b, fn () => DB::table('vehicle_incidents')->count()))->toBe(1);
});

it('needs fleet.manage to set the vehicle status from an incident', function () {
    [$b, $v] = v5Assigned('IN6');
    fltActAs($b, ['fleet.view', 'fleet.incidents']);
    $body = ['vehicle_id' => $v->id, 'type' => 'theft', 'occurred_on' => v5Date(0), 'description' => 'Taken'];

    $this->postJson('/api/v1/vehicle-incidents', $body + ['set_vehicle_status' => true])->assertForbidden();
    expect(BusinessContext::run($b, fn () => Vehicle::find($v->id)->status))->toBe('assigned');

    $this->postJson('/api/v1/vehicle-incidents', $body)->assertCreated()->assertJsonPath('data.vehicle.status', 'assigned');
});

it('needs fleet.manage and an authorisation reference for a repossession', function () {
    [$b, $v] = v5Assigned('IN4');
    fltActAs($b, ['fleet.view', 'fleet.incidents']);
    $body = ['vehicle_id' => $v->id, 'type' => 'repossession', 'occurred_on' => v5Date(0), 'description' => 'Recovered', 'authorization_reference' => 'Court order 7/2026'];
    $this->postJson('/api/v1/vehicle-incidents', $body)->assertForbidden();

    fltActAs($b);
    $this->postJson('/api/v1/vehicle-incidents', array_merge($body, ['authorization_reference' => null]))
        ->assertStatus(422)->assertJsonPath('errors.authorization_reference.0', 'A repossession needs the legal authorisation reference.');
    $this->postJson('/api/v1/vehicle-incidents', $body)->assertCreated()->assertJsonPath('data.authorization_reference', 'Court order 7/2026');
});

it('updates insurance details and resolves an incident once', function () {
    [$b, $v] = v5Assigned('IN5');
    fltActAs($b);
    $id = $this->postJson('/api/v1/vehicle-incidents', ['vehicle_id' => $v->id, 'type' => 'accident', 'occurred_on' => v5Date(-2), 'description' => 'Crash'])->json('data.id');

    $this->patchJson("/api/v1/vehicle-incidents/{$id}", ['insurance_claim_reference' => 'CL-9', 'insurance_status' => 'paid', 'insurance_amount' => 250000])
        ->assertOk()->assertJsonPath('data.insurance_status', 'paid')->assertJsonPath('data.insurance_amount', 250000);
    $this->postJson("/api/v1/vehicle-incidents/{$id}/resolve", ['resolution' => 'Repaired', 'resolved_on' => v5Date(-3)])
        ->assertStatus(422)->assertJsonValidationErrors('resolved_on');
    $this->postJson("/api/v1/vehicle-incidents/{$id}/resolve", ['resolution' => 'Repaired', 'resolved_on' => v5Date(0)])
        ->assertOk()->assertJsonPath('data.status', 'resolved');
    $this->postJson("/api/v1/vehicle-incidents/{$id}/resolve", ['resolution' => 'x', 'resolved_on' => v5Date(0)])->assertStatus(422);
    $this->patchJson("/api/v1/vehicle-incidents/{$id}", ['location' => 'x'])->assertStatus(422)->assertJsonPath('errors.incident.0', 'A resolved incident cannot be changed.');

    $this->getJson('/api/v1/vehicle-incidents?status=resolved')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/vehicle-incidents?status=open')->assertOk()->assertJsonCount(0, 'data');
});

// ---------------------------------------------------------------- reminders

it('lists reminders inside their window and licences expiring soon as due', function () {
    [$b, $v, $d] = v5Assigned('RM1');
    fltActAs($b);
    $add = fn (array $over) => $this->postJson('/api/v1/fleet-reminders', array_merge(['vehicle_id' => $v->id, 'kind' => 'insurance', 'due_on' => v5Date(10)], $over));

    $add([])->assertCreated()->assertJsonPath('data.title', 'Insurance')->assertJsonPath('data.days_left', 10)->assertJsonPath('data.remind_days_before', 14);
    $add(['kind' => 'road_licence', 'due_on' => v5Date(40)])->assertCreated();                      // not yet in window
    $add(['kind' => 'other', 'title' => 'Fire extinguisher', 'due_on' => v5Date(-2)])->assertCreated(); // overdue
    $add(['kind' => 'inspection', 'due_on' => v5Date(5), 'remind_days_before' => 3])->assertCreated();  // window opens in 2 days

    $due = $this->getJson('/api/v1/fleet-reminders/due')->assertOk()->json('data');
    expect(array_column($due, 'title'))->toBe(['Fire extinguisher', 'Driving licence', 'Insurance'])
        ->and($due[0]['days_left'])->toBe(-2)
        ->and($due[1]['source'])->toBe('licence')
        ->and($due[1]['driver']['id'])->toBe($d->id);

    $this->getJson('/api/v1/vehicles/summary')->assertOk()->assertJsonPath('data.reminders_due', 3);
    $this->getJson('/api/v1/fleet-reminders')->assertOk()->assertJsonCount(4, 'data');
});

it('marks a reminder done and creates the next one; edits and deletes only open ones', function () {
    [$b, $v] = v5Assigned('RM2');
    fltActAs($b);
    $id = $this->postJson('/api/v1/fleet-reminders', ['vehicle_id' => $v->id, 'kind' => 'insurance', 'due_on' => v5Date(3), 'remind_days_before' => 30, 'notes' => 'Jubilee'])->json('data.id');

    $this->patchJson("/api/v1/fleet-reminders/{$id}", ['vehicle_id' => 1])->assertStatus(422);
    $this->patchJson("/api/v1/fleet-reminders/{$id}", ['due_on' => v5Date(4)])->assertOk()->assertJsonPath('data.due_on', v5Date(4));
    $this->postJson("/api/v1/fleet-reminders/{$id}/done", ['next_due_on' => v5Date(4)])->assertStatus(422)->assertJsonValidationErrors('next_due_on');
    $res = $this->postJson("/api/v1/fleet-reminders/{$id}/done", ['note' => 'Renewed', 'next_due_on' => v5Date(369)])->assertOk();
    expect($res->json('data.done_note'))->toBe('Renewed')
        ->and($res->json('next.due_on'))->toBe(v5Date(369))
        ->and($res->json('next.remind_days_before'))->toBe(30)
        ->and($res->json('next.notes'))->toBe('Jubilee');

    $this->patchJson("/api/v1/fleet-reminders/{$id}", ['notes' => 'x'])->assertStatus(422)->assertJsonPath('errors.reminder.0', 'This reminder is already done.');
    $this->deleteJson("/api/v1/fleet-reminders/{$id}")->assertStatus(422);
    $this->deleteJson('/api/v1/fleet-reminders/'.$res->json('next.id'))->assertNoContent();
    $this->getJson('/api/v1/fleet-reminders?state=done')->assertJsonCount(1, 'data');

    fltActAs($b, ['fleet.view']);
    $this->postJson('/api/v1/fleet-reminders', ['vehicle_id' => $v->id, 'kind' => 'insurance', 'due_on' => v5Date(3)])->assertForbidden();
});

it('keeps V5 records per business and closes them to retail', function () {
    [$b1, $v1] = v5Assigned('IS1');
    [$b2] = v5Assigned('IS2');
    fltActAs($b1);
    $this->postJson('/api/v1/vehicle-expenses', ['vehicle_id' => $v1->id, 'category' => 'fuel', 'amount' => 1000, 'spent_on' => v5Date(0), 'description' => 'x'])->assertCreated();
    $this->postJson('/api/v1/fleet-reminders', ['vehicle_id' => $v1->id, 'kind' => 'insurance', 'due_on' => v5Date(1)])->assertCreated();

    fltActAs($b2);
    $this->getJson('/api/v1/vehicle-expenses')->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/fleet-reminders')->assertJsonCount(0, 'data');
    $this->postJson('/api/v1/fleet-reminders', ['vehicle_id' => $v1->id, 'kind' => 'insurance', 'due_on' => v5Date(1)])
        ->assertStatus(422)->assertJsonPath('errors.vehicle_id.0', 'The selected vehicle is invalid.');
    expect(BusinessContext::run($b1, fn () => FleetReminder::count()))->toBe(1);
});
