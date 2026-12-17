<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\RentalAgreement;
use App\Support\BusinessContext;
use Carbon\Carbon;

/* SRS decision 8 (17 Dec 2026): settle the security deposit when an agreement ends. */

require_once __DIR__.'/fleet_helpers.php';

function dsDate(int $offset): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->addDays($offset)->toDateString();
}

/** An agreement with a deposit, assigned through the API $ago days ago; ended $endAgo days ago when given. */
function dsAgreement(Business $b, string $plate, float $deposit, ?int $endAgo = 1): RentalAgreement
{
    $v = fltVehicle($b, fltType($b), $plate);
    $d = BusinessContext::run($b, fn () => Driver::create(['full_name' => 'Driver '.$plate, 'phone' => '2557'.str_pad((string) (crc32($plate) % 100000000), 8, '0', STR_PAD_LEFT)]));
    fltActAs($b);
    $assignmentId = test()->postJson('/api/v1/assignments', [
        'vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => dsDate(-10),
        'rent' => ['frequency' => 'daily', 'amount' => 10000, 'deposit_amount' => $deposit],
    ])->assertCreated()->json('data.id');
    if ($endAgo !== null) {
        test()->postJson("/api/v1/assignments/{$assignmentId}/end", ['ends_on' => dsDate(-$endAgo), 'reason' => 'Returned'])->assertOk();
    }

    return BusinessContext::run($b, fn () => RentalAgreement::where('vehicle_id', $v->id)->firstOrFail());
}

function dsSettle(RentalAgreement $a, array $body): \Illuminate\Testing\TestResponse
{
    return test()->postJson("/api/v1/rental-agreements/{$a->id}/deposit-settlement", $body + ['settled_on' => dsDate(0)]);
}

it('refunds the deposit in full, once', function () {
    $b = fltBusiness();
    $a = dsAgreement($b, 'DS1', 200000);

    dsSettle($a, ['refunded' => 200000])->assertOk()
        ->assertJsonPath('data.deposit_settlement.outcome', 'refunded')
        ->assertJsonPath('data.deposit_settlement.refunded', 200000)
        ->assertJsonPath('data.deposit_settlement.deducted', 0)
        ->assertJsonPath('data.deposit_settlement.settled_on', dsDate(0))
        ->assertJsonPath('data.deposit_settlement.by', fn ($n) => $n !== null);

    dsSettle($a, ['refunded' => 0, 'reason' => 'x'])->assertUnprocessable()
        ->assertJsonPath('errors.deposit.0', 'The deposit was already settled.');
    $this->getJson("/api/v1/rental-agreements/{$a->id}")->assertJsonPath('data.deposit_settlement.outcome', 'refunded');
});

it('deducts part of the deposit, or forfeits it, with a reason', function () {
    $b = fltBusiness();
    $part = dsAgreement($b, 'DS2', 200000);
    dsSettle($part, ['refunded' => 150000])->assertUnprocessable()->assertJsonValidationErrors('reason');
    dsSettle($part, ['refunded' => 150000, 'reason' => 'Broken mirror'])->assertOk()
        ->assertJsonPath('data.deposit_settlement.outcome', 'deducted')
        ->assertJsonPath('data.deposit_settlement.deducted', 50000)
        ->assertJsonPath('data.deposit_settlement.reason', 'Broken mirror');

    $all = dsAgreement($b, 'DS3', 100000);
    dsSettle($all, ['refunded' => 0, 'reason' => 'Vehicle abandoned'])->assertOk()
        ->assertJsonPath('data.deposit_settlement.outcome', 'forfeited')
        ->assertJsonPath('data.deposit_settlement.deducted', 100000);
});

it('settles only an ended agreement with a deposit, within the deposit, on a valid date', function () {
    $b = fltBusiness();
    $active = dsAgreement($b, 'DS4', 100000, endAgo: null);
    dsSettle($active, ['refunded' => 100000])->assertUnprocessable()
        ->assertJsonPath('errors.deposit.0', 'Settle the deposit after the agreement has ended.');

    $none = dsAgreement($b, 'DS5', 0);
    dsSettle($none, ['refunded' => 0])->assertUnprocessable()->assertJsonPath('errors.deposit.0', 'This agreement has no deposit to settle.');

    $a = dsAgreement($b, 'DS6', 100000, endAgo: 2);
    dsSettle($a, ['refunded' => 100001])->assertUnprocessable()->assertJsonValidationErrors('refunded');
    dsSettle($a, ['refunded' => -1])->assertUnprocessable()->assertJsonValidationErrors('refunded');
    dsSettle($a, ['refunded' => 100000, 'settled_on' => dsDate(1)])->assertUnprocessable()->assertJsonValidationErrors('settled_on');
    dsSettle($a, ['refunded' => 100000, 'settled_on' => dsDate(-3)])->assertUnprocessable()->assertJsonValidationErrors('settled_on');
});

it('needs rent.manage', function () {
    $b = fltBusiness();
    $a = dsAgreement($b, 'DS7', 100000);
    fltActAs($b, ['rent.view']);
    dsSettle($a, ['refunded' => 100000])->assertForbidden();
});

it('freezes the deposit amount once it is settled', function () {
    $b = fltBusiness();
    $a = dsAgreement($b, 'DS8', 100000);
    dsSettle($a, ['refunded' => 100000])->assertOk();

    $this->patchJson("/api/v1/rental-agreements/{$a->id}", ['deposit_amount' => 90000])->assertUnprocessable()
        ->assertJsonPath('errors.deposit_amount.0', 'The deposit was already settled and can no longer change.');
    $this->patchJson("/api/v1/rental-agreements/{$a->id}", ['notes' => 'Still editable'])->assertOk();
});
