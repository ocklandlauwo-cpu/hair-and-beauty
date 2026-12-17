<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\RentalAgreement;
use App\Support\BusinessContext;
use Carbon\Carbon;

/* Owner request (18 Dec 2026): cancel an agreement entered by mistake; no overlapping assignments. */

require_once __DIR__.'/fleet_helpers.php';

function acDate(int $offset): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->addDays($offset)->toDateString();
}

function acDriver(Business $b, string $phone): Driver
{
    return BusinessContext::run($b, fn () => Driver::create(['full_name' => 'Driver '.$phone, 'phone' => $phone]));
}

/** Assigns $d to $v from $startAgo days ago with daily rent; returns [assignment id, agreement]. */
function acAssign(Business $b, $v, Driver $d, int $startAgo): array
{
    $id = test()->postJson('/api/v1/assignments', [
        'vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => acDate(-$startAgo),
        'rent' => ['frequency' => 'daily', 'amount' => 10000],
    ])->assertCreated()->json('data.id');

    return [$id, BusinessContext::run($b, fn () => RentalAgreement::withoutGlobalScopes()->where('vehicle_assignment_id', $id)->firstOrFail())];
}

it('refuses an assignment that starts before the vehicle\'s or driver\'s previous one ended', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'AC1');
    $d = acDriver($b, '255711000001');
    [$first] = acAssign($b, $v, $d, 10);
    $this->postJson("/api/v1/assignments/{$first}/end", ['ends_on' => acDate(-2), 'reason' => 'Returned'])->assertOk();
    fltActAs($b, ['fleet.view', 'assignments.manage']); // assigns without rent, so the date check is reached

    // Back-dated into the ended assignment: refused, for the vehicle and for the driver.
    $other = acDriver($b, '255711000002');
    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $other->id, 'starts_on' => acDate(-5)])
        ->assertUnprocessable()->assertJsonValidationErrors('starts_on');
    $v2 = fltVehicle($b, fltType($b), 'AC2');
    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v2->id, 'driver_id' => $d->id, 'starts_on' => acDate(-5)])
        ->assertUnprocessable()->assertJsonValidationErrors('starts_on');

    // From the day it ended (a same-day handover) or later: fine.
    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $other->id, 'starts_on' => acDate(-2)])->assertCreated();
});

it('cancels an agreement entered by mistake once it has no counted payment, and hides it', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'AC3');
    $d = acDriver($b, '255711000003');
    [$assignment, $a] = acAssign($b, $v, $d, 6);
    $this->postJson("/api/v1/assignments/{$assignment}/end", ['ends_on' => acDate(-1), 'reason' => 'Wrong type'])->assertOk();
    $payment = $this->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $a->id, 'amount' => 30000, 'paid_on' => acDate(-1), 'payment_method' => 'cash'])
        ->assertCreated()->json('data.id');

    $this->postJson("/api/v1/rental-agreements/{$a->id}/cancel", ['reason' => 'Entered twice'])->assertUnprocessable()
        ->assertJsonPath('errors.agreement.0', 'Void or reject its payments first: a cancelled agreement keeps no money.');

    $this->postJson("/api/v1/rent-payments/{$payment}/void", ['reason' => 'Recorded twice'])->assertOk();
    $this->postJson("/api/v1/rental-agreements/{$a->id}/cancel", ['reason' => ''])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/rental-agreements/{$a->id}/cancel", ['reason' => 'Entered twice'])->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancellation.reason', 'Entered twice');

    // Gone from the list, the dashboard and the driver's agreements; still openable on its own page.
    expect(collect($this->getJson('/api/v1/rental-agreements')->json('data'))->pluck('id'))->not->toContain($a->id);
    expect(collect($this->getJson('/api/v1/rental-agreements?status=cancelled')->json('data'))->pluck('id'))->toContain($a->id);
    $this->getJson("/api/v1/rental-agreements/{$a->id}")->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect((float) $this->getJson('/api/v1/vehicle-dashboard')->assertOk()->json('data.money.expected'))->toBe(0.0);

    // Cancelling twice, recording a payment on it: refused.
    $this->postJson("/api/v1/rental-agreements/{$a->id}/cancel", ['reason' => 'Again'])->assertUnprocessable();
    $this->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $a->id, 'amount' => 1000, 'paid_on' => acDate(0), 'payment_method' => 'cash'])
        ->assertUnprocessable();
});

it('lets a cancelled assignment\'s dates be used again, and its assignment take a new agreement', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'AC4');
    $d = acDriver($b, '255711000004');
    [$assignment, $a] = acAssign($b, $v, $d, 6);
    $this->postJson("/api/v1/rental-agreements/{$a->id}/cancel", ['reason' => 'Wrong rent type'])->assertOk();

    // The same open assignment can get the right agreement now.
    $this->postJson('/api/v1/rental-agreements', ['vehicle_assignment_id' => $assignment, 'starts_on' => acDate(-6), 'frequency' => 'daily', 'amount' => 12000])
        ->assertCreated();
});

it('needs rent.manage and refuses a transferred agreement', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'AC5');
    [, $a] = acAssign($b, $v, acDriver($b, '255711000005'), 3);

    fltActAs($b, ['rent.view', 'fleet.view']);
    $this->postJson("/api/v1/rental-agreements/{$a->id}/cancel", ['reason' => 'x'])->assertForbidden();
});

it('offers no deposit settlement or contract on a cancelled agreement', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'AC6');
    [, $a] = acAssign($b, $v, acDriver($b, '255711000006'), 3);
    $this->postJson("/api/v1/rental-agreements/{$a->id}/cancel", ['reason' => 'Mistake'])->assertOk();

    $this->postJson("/api/v1/rental-agreements/{$a->id}/deposit-settlement", ['refunded' => 0, 'settled_on' => acDate(0), 'reason' => 'x'])
        ->assertUnprocessable();
    $this->postJson("/api/v1/rental-agreements/{$a->id}/contracts")->assertNotFound();
});

it('still counts an assignment that took a new agreement after a cancelled one', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'AC7');
    $d = acDriver($b, '255711000007');
    [$assignment, $wrong] = acAssign($b, $v, $d, 10);
    $this->postJson("/api/v1/rental-agreements/{$wrong->id}/cancel", ['reason' => 'Wrong type'])->assertOk();
    $this->postJson('/api/v1/rental-agreements', ['vehicle_assignment_id' => $assignment, 'starts_on' => acDate(-10), 'frequency' => 'daily', 'amount' => 10000])
        ->assertCreated();
    $this->postJson("/api/v1/assignments/{$assignment}/end", ['ends_on' => acDate(-2), 'reason' => 'Returned'])->assertOk();

    // The assignment has a live agreement for those days: a back-dated one is still refused.
    fltActAs($b, ['fleet.view', 'assignments.manage']);
    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => acDriver($b, '255711000008')->id, 'starts_on' => acDate(-5)])
        ->assertUnprocessable()->assertJsonValidationErrors('starts_on');
});

it('ignores an assignment whose only agreement was cancelled', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'AC8');
    [$assignment, $wrong] = acAssign($b, $v, acDriver($b, '255711000009'), 10);
    $this->postJson("/api/v1/assignments/{$assignment}/end", ['ends_on' => acDate(-2), 'reason' => 'Mistake'])->assertOk();
    $this->postJson("/api/v1/rental-agreements/{$wrong->id}/cancel", ['reason' => 'Entered by mistake'])->assertOk();

    fltActAs($b, ['fleet.view', 'assignments.manage']);
    $this->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => acDriver($b, '255711000010')->id, 'starts_on' => acDate(-8)])
        ->assertCreated();
});
