<?php

use App\Models\Driver;
use App\Models\PaymentMethod;
use App\Models\RentalAgreement;
use App\Models\RentPayment;
use App\Models\VehicleAssignment;
use App\Services\Rent\RentLedger;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/* Vehicle V2, Task 5: record and void rent payments. */

require_once __DIR__.'/fleet_helpers.php';

function rpyDate(int $offsetDays): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->addDays($offsetDays)->toDateString();
}

/** A daily 10,000 agreement that started 5 days ago (ended 1 day ago when $ended). */
function rpyAgreement(string $plate, bool $ended = false): array
{
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), $plate);
    $ag = BusinessContext::run($b, function () use ($v, $plate, $ended) {
        $d = Driver::create(['full_name' => 'Driver '.$plate, 'phone' => '2556'.str_pad((string) (crc32($plate) % 100000000), 8, '0', STR_PAD_LEFT)]);
        $a = VehicleAssignment::create([
            'vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => rpyDate(-5),
            'ends_on' => $ended ? rpyDate(-1) : null, 'end_reason' => $ended ? 'x' : null,
        ]);
        $ag = RentalAgreement::create([
            'vehicle_assignment_id' => $a->id, 'vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => rpyDate(-5),
            'ends_on' => $ended ? rpyDate(-1) : null, 'status' => $ended ? 'ended' : 'active', 'deposit_amount' => 0,
        ]);
        $ag->terms()->create(['effective_from' => rpyDate(-5), 'frequency' => 'daily', 'amount' => 10000, 'grace_days' => 0]);

        return $ag;
    });

    return [$b, $ag];
}

function rpyBody(RentalAgreement $ag, array $over = []): array
{
    return array_merge(['rental_agreement_id' => $ag->id, 'amount' => 20000, 'paid_on' => rpyDate(0), 'payment_method' => 'cash'], $over);
}

function rpyPaid($b, RentalAgreement $ag): float
{
    return BusinessContext::run($b, fn () => RentLedger::for(RentalAgreement::find($ag->id))['totals']['paid']);
}

it('records a payment, copying the driver, and the ledger counts it', function () {
    [$b, $ag] = rpyAgreement('RP1');
    $user = fltActAs($b);

    $this->postJson('/api/v1/rent-payments', rpyBody($ag, ['reference' => '  mp 123   abc ', 'notes' => 'Week 1']))
        ->assertCreated()
        ->assertJsonPath('data.amount', 20000)
        ->assertJsonPath('data.reference', 'mp 123 abc')
        ->assertJsonPath('data.driver.id', $ag->driver_id)
        ->assertJsonPath('data.recorded_by.id', $user->id);

    expect(rpyPaid($b, $ag))->toEqual(20000);
});

it('refuses the same reference with different case and spaces (Review Focus #2)', function () {
    [$b, $ag] = rpyAgreement('RP2');
    fltActAs($b);

    $this->postJson('/api/v1/rent-payments', rpyBody($ag, ['reference' => 'abc 123']))->assertCreated();
    $this->postJson('/api/v1/rent-payments', rpyBody($ag, ['reference' => 'ABC  123', 'amount' => 5000]))
        ->assertStatus(422)->assertJsonPath('errors.reference.0', 'This reference has already been recorded.');
});

it('answers 422, not 500, when the unique index catches a race', function () {
    [$b, $ag] = rpyAgreement('RP3');
    fltActAs($b);

    // Another request inserts the same reference between our check and our insert.
    RentPayment::creating(function (RentPayment $p) use ($b, $ag) {
        static $done = false;
        if (! $done) {
            $done = true;
            DB::table('rent_payments')->insert([
                'business_id' => $b->id, 'rental_agreement_id' => $ag->id, 'driver_id' => $ag->driver_id, 'amount' => 1000,
                'paid_on' => rpyDate(0), 'payment_method' => 'cash', 'reference' => 'RACE 1', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });

    $this->postJson('/api/v1/rent-payments', rpyBody($ag, ['reference' => 'race 1']))
        ->assertStatus(422)->assertJsonPath('errors.reference.0', 'This reference has already been recorded.');
});

it('lets a voided reference be recorded again', function () {
    [$b, $ag] = rpyAgreement('RP4');
    fltActAs($b);
    $id = $this->postJson('/api/v1/rent-payments', rpyBody($ag, ['reference' => 'TX9']))->json('data.id');

    $this->postJson("/api/v1/rent-payments/{$id}/void", ['reason' => 'Wrong driver'])
        ->assertOk()->assertJsonPath('data.void_reason', 'Wrong driver')->assertJsonPath('data.voided_at', fn ($v) => $v !== null);
    expect(rpyPaid($b, $ag))->toEqual(0);

    $this->postJson('/api/v1/rent-payments', rpyBody($ag, ['reference' => 'tx9']))->assertCreated();
});

it('validates the date, amount and method', function (Closure $over, string $field) {
    [$b, $ag] = rpyAgreement('RP5');
    fltActAs($b);
    BusinessContext::run($b, fn () => PaymentMethod::where('code', 'tigo')->update(['is_active' => false]));

    $this->postJson('/api/v1/rent-payments', rpyBody($ag, $over()))->assertStatus(422)->assertJsonValidationErrors($field);
})->with([
    'future date' => [fn () => ['paid_on' => rpyDate(1)], 'paid_on'],
    'before agreement start' => [fn () => ['paid_on' => rpyDate(-6)], 'paid_on'],
    'inactive method' => [fn () => ['payment_method' => 'tigo'], 'payment_method'],
    'unknown method' => [fn () => ['payment_method' => 'gold'], 'payment_method'],
    'zero amount' => [fn () => ['amount' => 0], 'amount'],
    'three decimals' => [fn () => ['amount' => 10.555], 'amount'],
]);

it('records on an ended agreement', function () {
    [$b, $ag] = rpyAgreement('RP6', ended: true);
    fltActAs($b);

    $this->postJson('/api/v1/rent-payments', rpyBody($ag))->assertCreated();
});

it('refuses another business agreement with 422', function () {
    [, $theirs] = rpyAgreement('RP7');
    [$mine] = rpyAgreement('RP7B');
    fltActAs($mine);

    $this->postJson('/api/v1/rent-payments', rpyBody($theirs))->assertStatus(422)->assertJsonValidationErrors('rental_agreement_id');
});

it('needs a reason and voids only once', function () {
    [$b, $ag] = rpyAgreement('RP8');
    fltActAs($b);
    $id = $this->postJson('/api/v1/rent-payments', rpyBody($ag))->json('data.id');

    $this->postJson("/api/v1/rent-payments/{$id}/void", [])->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/rent-payments/{$id}/void", ['reason' => 'x'])->assertOk();
    $this->postJson("/api/v1/rent-payments/{$id}/void", ['reason' => 'again'])->assertStatus(422);
});

it('lists payments latest first, hiding voided ones unless asked', function () {
    [$b, $ag] = rpyAgreement('RP9');
    fltActAs($b);
    $old = $this->postJson('/api/v1/rent-payments', rpyBody($ag, ['paid_on' => rpyDate(-3)]))->json('data.id');
    $new = $this->postJson('/api/v1/rent-payments', rpyBody($ag, ['paid_on' => rpyDate(-1), 'amount' => 15000]))->json('data.id');
    $voided = $this->postJson('/api/v1/rent-payments', rpyBody($ag, ['paid_on' => rpyDate(0), 'amount' => 1000]))->json('data.id');
    $this->postJson("/api/v1/rent-payments/{$voided}/void", ['reason' => 'x']);

    $ids = fn (string $qs) => collect($this->getJson('/api/v1/rent-payments'.$qs)->assertOk()->json('data'))->pluck('id')->all();
    expect($ids("?rental_agreement_id={$ag->id}"))->toBe([$new, $old])
        ->and($ids("?driver_id={$ag->driver_id}&include_voided=1"))->toBe([$voided, $new, $old]);

    $this->getJson('/api/v1/rent-payments')->assertJsonPath('data.0.vehicle.plate_number', 'RP9')->assertJsonPath('meta.per_page', 50);
});

it('checks the record and void permissions separately', function () {
    [$b, $ag] = rpyAgreement('RP10');
    fltActAs($b, ['fleet.view', 'rent.view', 'payments.record']);
    $id = $this->postJson('/api/v1/rent-payments', rpyBody($ag))->assertCreated()->json('data.id');
    $this->postJson("/api/v1/rent-payments/{$id}/void", ['reason' => 'x'])->assertForbidden();

    fltActAs($b, ['fleet.view', 'rent.view']);
    $this->postJson('/api/v1/rent-payments', rpyBody($ag, ['amount' => 1]))->assertForbidden();
    $this->getJson('/api/v1/rent-payments')->assertOk();

    fltActAs($b, ['fleet.view']);
    $this->getJson('/api/v1/rent-payments')->assertForbidden();
});
