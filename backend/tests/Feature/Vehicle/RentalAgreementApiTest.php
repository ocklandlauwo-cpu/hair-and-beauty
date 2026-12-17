<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\Plan;
use App\Models\RentalAgreement;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Support\BusinessContext;
use App\Support\BusinessDefaults;
use App\Support\Permissions;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;

/* Vehicle V2, Task 3: rental agreements tied to assignments. */

require_once __DIR__.'/fleet_helpers.php';

function ragToday(): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->toDateString();
}

function ragDaysAgo(int $n): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->subDays($n)->toDateString();
}

/** @return array{0: Business, 1: Vehicle, 2: Driver} */
function ragSetup(string $plate, string $phone): array
{
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), $plate);
    $d = BusinessContext::run($b, fn () => Driver::create(['full_name' => 'Driver '.$phone, 'phone' => $phone]));

    return [$b, $v, $d];
}

function ragOpenAssignment(Business $b, Vehicle $v, Driver $d, ?string $start = null, ?string $end = null): VehicleAssignment
{
    return BusinessContext::run($b, function () use ($v, $d, $start, $end) {
        $a = VehicleAssignment::create(['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => $start ?? ragDaysAgo(10), 'ends_on' => $end, 'end_reason' => $end ? 'x' : null]);
        if ($end === null) {
            $v->update(['status' => 'assigned']);
        }

        return $a;
    });
}

function ragAgreementCount(Business $b): int
{
    return BusinessContext::run($b, fn () => RentalAgreement::count());
}

function ragRent(array $over = []): array
{
    return array_merge(['frequency' => 'daily', 'amount' => 10000], $over);
}

it('creates an agreement for an open assignment with its first term', function () {
    [$b, $v, $d] = ragSetup('RG1', '255700000201');
    $a = ragOpenAssignment($b, $v, $d);
    $user = fltActAs($b);

    $id = $this->postJson('/api/v1/rental-agreements', ['vehicle_assignment_id' => $a->id, 'starts_on' => ragDaysAgo(5)] + ragRent(['deposit_amount' => 50000, 'notes' => 'hi']))
        ->assertCreated()
        ->assertJsonPath('data.status', 'active')
        ->json('data.id');

    BusinessContext::run($b, function () use ($id, $a, $v, $d, $user) {
        $ag = RentalAgreement::with('terms')->find($id);
        expect($ag->vehicle_assignment_id)->toBe($a->id)->and($ag->vehicle_id)->toBe($v->id)->and($ag->driver_id)->toBe($d->id)
            ->and($ag->starts_on->toDateString())->toBe(ragDaysAgo(5))
            ->and((float) $ag->deposit_amount)->toBe(50000.0)->and($ag->created_by)->toBe($user->id)
            ->and($ag->terms)->toHaveCount(1)
            ->and($ag->terms[0]->effective_from->toDateString())->toBe(ragDaysAgo(5))
            ->and((float) $ag->terms[0]->amount)->toBe(10000.0)->and($ag->terms[0]->grace_days)->toBe(0);
    });
});

it('refuses a second agreement for the same assignment', function () {
    [$b, $v, $d] = ragSetup('RG2', '255700000202');
    $a = ragOpenAssignment($b, $v, $d);
    fltActAs($b);
    $payload = ['vehicle_assignment_id' => $a->id, 'starts_on' => ragDaysAgo(5)] + ragRent();

    $this->postJson('/api/v1/rental-agreements', $payload)->assertCreated();
    $this->postJson('/api/v1/rental-agreements', $payload + ['notes' => 'again'])
        ->assertStatus(422)->assertJsonPath('errors.vehicle_assignment_id.0', 'This assignment already has a rent agreement.');
    expect(ragAgreementCount($b))->toBe(1);
});

it('refuses an agreement for an ended assignment', function () {
    [$b, $v, $d] = ragSetup('RG3', '255700000203');
    $a = ragOpenAssignment($b, $v, $d, ragDaysAgo(10), ragDaysAgo(2));
    fltActAs($b);

    $this->postJson('/api/v1/rental-agreements', ['vehicle_assignment_id' => $a->id, 'starts_on' => ragDaysAgo(5)] + ragRent())
        ->assertStatus(422)->assertJsonValidationErrors('vehicle_assignment_id');
});

it('refuses a start before the assignment or in the future', function (callable $date) {
    [$b, $v, $d] = ragSetup('RG4', '255700000204');
    $a = ragOpenAssignment($b, $v, $d, ragDaysAgo(10));
    fltActAs($b);

    $this->postJson('/api/v1/rental-agreements', ['vehicle_assignment_id' => $a->id, 'starts_on' => $date()] + ragRent())
        ->assertStatus(422)->assertJsonValidationErrors('starts_on');
    expect(ragAgreementCount($b))->toBe(0);
})->with([
    'before assignment' => [fn () => ragDaysAgo(11)],
    'future' => [fn () => Carbon::now('Africa/Dar_es_Salaam')->addDay()->toDateString()],
]);

it('validates the terms', function (array $over, string $field) {
    [$b, $v, $d] = ragSetup('RG5', '255700000205');
    $a = ragOpenAssignment($b, $v, $d);
    fltActAs($b);

    $this->postJson('/api/v1/rental-agreements', array_merge(['vehicle_assignment_id' => $a->id, 'starts_on' => ragDaysAgo(5)], ragRent(), $over))
        ->assertStatus(422)->assertJsonValidationErrors($field);
})->with([
    'weekly without weekday' => [['frequency' => 'weekly'], 'due_weekday'],
    'daily with weekday' => [['due_weekday' => 3], 'due_weekday'],
    'weekday 8' => [['frequency' => 'weekly', 'due_weekday' => 8], 'due_weekday'],
    'zero amount' => [['amount' => 0], 'amount'],
    'three decimals' => [['amount' => 10.123], 'amount'],
    'grace 31' => [['grace_days' => 31], 'grace_days'],
    'bad frequency' => [['frequency' => 'yearly'], 'frequency'],
    'monthly without due day' => [['frequency' => 'monthly'], 'due_day'],
    'monthly due day 32' => [['frequency' => 'monthly', 'due_day' => 32], 'due_day'],
    'monthly with weekday' => [['frequency' => 'monthly', 'due_day' => 5, 'due_weekday' => 3], 'due_weekday'],
    'daily with due day' => [['due_day' => 5], 'due_day'],
    'weekly with due day' => [['frequency' => 'weekly', 'due_weekday' => 6, 'due_day' => 5], 'due_day'],
    'negative deposit' => [['deposit_amount' => -1], 'deposit_amount'],
]);

it('accepts a weekly agreement with weekday and grace', function () {
    [$b, $v, $d] = ragSetup('RG6', '255700000206');
    $a = ragOpenAssignment($b, $v, $d);
    fltActAs($b);

    $this->postJson('/api/v1/rental-agreements', ['vehicle_assignment_id' => $a->id, 'starts_on' => ragDaysAgo(5)] + ragRent(['frequency' => 'weekly', 'due_weekday' => 6, 'grace_days' => 2]))
        ->assertCreated();
});

it('accepts a monthly agreement with its due day', function () {
    [$b, $v, $d] = ragSetup('RG6M', '255700000216');
    $a = ragOpenAssignment($b, $v, $d);
    fltActAs($b);

    $id = $this->postJson('/api/v1/rental-agreements', ['vehicle_assignment_id' => $a->id, 'starts_on' => ragDaysAgo(5)] + ragRent(['frequency' => 'monthly', 'amount' => 300000, 'due_day' => 31]))
        ->assertCreated()->json('data.id');
    $this->getJson("/api/v1/rental-agreements/{$id}")->assertOk()
        ->assertJsonPath('data.terms.0.frequency', 'monthly')
        ->assertJsonPath('data.terms.0.due_day', 31)
        ->assertJsonPath('data.terms.0.due_weekday', null);
});

it('needs rent.manage and a vehicle business', function () {
    [$b, $v, $d] = ragSetup('RG7', '255700000207');
    $a = ragOpenAssignment($b, $v, $d);
    fltActAs($b, ['fleet.view', 'assignments.manage', 'rent.view']);
    $this->postJson('/api/v1/rental-agreements', ['vehicle_assignment_id' => $a->id, 'starts_on' => ragDaysAgo(5)] + ragRent())->assertForbidden();

    $retail = Business::create([
        'name' => 'Retail', 'slug' => 'rag-retail-'.uniqid(), 'owner_name' => 'O', 'industry' => 'retail', 'business_type' => 'retail',
        'is_active' => true, 'plan_id' => Plan::where('code', 'professional')->value('id'), 'trial_ends_at' => now()->addDays(20)->toDateString(),
    ])->refresh();
    BusinessContext::run($retail, fn () => BusinessDefaults::seed('retail'));
    $user = BusinessContext::run($retail, fn () => User::factory()->admin()->create(['business_id' => $retail->id]));
    app('auth')->forgetGuards();
    Permissions::forget();
    Sanctum::actingAs($user);
    $this->postJson('/api/v1/rental-agreements', ['vehicle_assignment_id' => $a->id, 'starts_on' => ragDaysAgo(5)] + ragRent())
        ->assertForbidden()->assertJsonPath('code', 'business_type_mismatch');
});

it('assigns with rent and creates both', function () {
    [$b, $v, $d] = ragSetup('RG8', '255700000208');
    fltActAs($b);

    $res = $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => ragDaysAgo(3), 'rent' => ragRent(['deposit_amount' => 1000])])
        ->assertCreated();
    $id = $res->json('data.rental_agreement_id');
    expect($id)->not->toBeNull();

    BusinessContext::run($b, function () use ($id, $v) {
        $ag = RentalAgreement::with('terms')->find($id);
        expect($ag->starts_on->toDateString())->toBe(ragDaysAgo(3))->and($ag->terms)->toHaveCount(1)
            ->and(Vehicle::find($v->id)->status)->toBe('assigned');
    });
});

it('requires rent from a user holding rent.manage', function () {
    [$b, $v, $d] = ragSetup('RG9', '255700000209');
    fltActAs($b);

    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => ragToday()])
        ->assertStatus(422)->assertJsonValidationErrors('rent');
    expect(BusinessContext::run($b, fn () => Vehicle::find($v->id)->status))->toBe('available');
});

it('lets assignments.manage alone assign without rent but refuses rent', function () {
    [$b, $v, $d] = ragSetup('RG10', '255700000210');
    fltActAs($b, ['fleet.view', 'assignments.manage']);

    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => ragToday(), 'rent' => ragRent()])
        ->assertForbidden()->assertJsonPath('message', Permissions::DENIED_MESSAGE);
    expect(BusinessContext::run($b, fn () => Vehicle::find($v->id)->status))->toBe('available');

    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => ragToday()])
        ->assertCreated()->assertJsonPath('data.rental_agreement_id', null);
    expect(ragAgreementCount($b))->toBe(0);
});

it('rolls the assignment back when the agreement cannot be created', function () {
    [$b, $v, $d] = ragSetup('RG11', '255700000211');
    fltActAs($b);

    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => ragDaysAgo(3), 'rent' => ragRent(['starts_on' => ragDaysAgo(4)])])
        ->assertStatus(422)->assertJsonValidationErrors('rent.starts_on');

    expect(BusinessContext::run($b, fn () => Vehicle::find($v->id)->status))->toBe('available')
        ->and(BusinessContext::run($b, fn () => VehicleAssignment::count()))->toBe(0);
});

it('ends the agreement with the assignment on the same date', function () {
    [$b, $v, $d] = ragSetup('RG12', '255700000212');
    $a = ragOpenAssignment($b, $v, $d);
    $user = fltActAs($b);
    $id = $this->postJson('/api/v1/rental-agreements', ['vehicle_assignment_id' => $a->id, 'starts_on' => ragDaysAgo(5)] + ragRent())->json('data.id');

    $this->postJson("/api/v1/assignments/{$a->id}/end", ['ends_on' => ragDaysAgo(1), 'reason' => 'Returned'])->assertOk();

    $ag = BusinessContext::run($b, fn () => RentalAgreement::find($id));
    expect($ag->status)->toBe('ended')->and($ag->ends_on->toDateString())->toBe(ragDaysAgo(1))->and($ag->ended_by)->toBe($user->id);
});

it('refuses a back-dated end before the agreement start', function () {
    [$b, $v, $d] = ragSetup('RG13', '255700000213');
    $a = ragOpenAssignment($b, $v, $d);
    fltActAs($b);
    $id = $this->postJson('/api/v1/rental-agreements', ['vehicle_assignment_id' => $a->id, 'starts_on' => ragDaysAgo(5)] + ragRent())->json('data.id');

    $this->postJson("/api/v1/assignments/{$a->id}/end", ['ends_on' => ragDaysAgo(7), 'reason' => 'Returned'])
        ->assertStatus(422)->assertJsonPath('errors.ends_on.0', "The end date cannot be before the rent agreement's start (".ragDaysAgo(5).').');

    expect(BusinessContext::run($b, fn () => RentalAgreement::find($id)->status))->toBe('active')
        ->and(BusinessContext::run($b, fn () => VehicleAssignment::find($a->id)->ends_on))->toBeNull();
});

it('ends the agreement when the vehicle is stolen', function () {
    [$b, $v, $d] = ragSetup('RG14', '255700000214');
    $a = ragOpenAssignment($b, $v, $d);
    fltActAs($b);
    $id = $this->postJson('/api/v1/rental-agreements', ['vehicle_assignment_id' => $a->id, 'starts_on' => ragDaysAgo(5)] + ragRent())->json('data.id');

    $this->postJson("/api/v1/vehicles/{$v->id}/status", ['status' => 'stolen'])->assertOk();

    $ag = BusinessContext::run($b, fn () => RentalAgreement::find($id));
    expect($ag->status)->toBe('ended')->and($ag->ends_on->toDateString())->toBe(ragToday());
});
