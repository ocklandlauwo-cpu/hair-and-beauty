<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\RentalAgreement;
use App\Models\RentalCorrection;
use App\Models\RentalTerm;
use App\Models\VehicleAssignment;
use App\Services\Rent\RentLedger;
use App\Support\BusinessContext;
use Carbon\Carbon;

/* Vehicle V2, Task 4: rent changes and audited corrections. */

require_once __DIR__.'/fleet_helpers.php';

function rccDate(int $offsetDays): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->addDays($offsetDays)->toDateString();
}

function rccIsoWeekday(string $date): int
{
    return Carbon::createFromFormat('Y-m-d', $date)->dayOfWeekIso;
}

/** An agreement (with one term) on an open assignment that started $startAgo days ago. */
function rccAgreement(string $plate, array $term = [], int $startAgo = 5, ?int $endAgo = null): array
{
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), $plate);
    $ag = BusinessContext::run($b, function () use ($v, $plate, $term, $startAgo, $endAgo) {
        $d = Driver::create(['full_name' => 'Driver '.$plate, 'phone' => '2557'.str_pad((string) crc32($plate) % 100000000, 8, '0', STR_PAD_LEFT)]);
        $a = VehicleAssignment::create([
            'vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => rccDate(-$startAgo - 2),
            'ends_on' => $endAgo !== null ? rccDate(-$endAgo) : null, 'end_reason' => $endAgo !== null ? 'x' : null,
        ]);
        $ag = RentalAgreement::create([
            'vehicle_assignment_id' => $a->id, 'vehicle_id' => $v->id, 'driver_id' => $d->id,
            'starts_on' => rccDate(-$startAgo), 'ends_on' => $endAgo !== null ? rccDate(-$endAgo) : null,
            'status' => $endAgo !== null ? 'ended' : 'active', 'deposit_amount' => 0,
        ]);
        $ag->terms()->create(array_merge(['effective_from' => rccDate(-$startAgo), 'frequency' => 'daily', 'amount' => 10000, 'grace_days' => 0], $term));

        return $ag;
    });

    return [$b, $ag];
}

function rccTerms(Business $b, RentalAgreement $ag): array
{
    return BusinessContext::run($b, fn () => RentalTerm::where('rental_agreement_id', $ag->id)->orderBy('effective_from')->get()->all());
}

function rccCorrections(Business $b, RentalAgreement $ag): array
{
    return BusinessContext::run($b, fn () => RentalCorrection::where('rental_agreement_id', $ag->id)->orderBy('id')->get(['field', 'old_value', 'new_value', 'rental_term_id', 'reason'])->toArray());
}

// --- Rent changes -----------------------------------------------------------

it('snaps a weekly change to the day after the due day (Review Focus #4)', function () {
    $due = rccDate(7);
    [$b, $ag] = rccAgreement('RC1', ['frequency' => 'weekly', 'due_weekday' => rccIsoWeekday($due)]);
    fltActAs($b);

    $snap = fn (string $d) => $this->getJson("/api/v1/rental-agreements/{$ag->id}/terms/preview?effective_from={$d}")->assertOk()->json('data.effective_from');

    expect($snap($due))->toBe(rccDate(8))           // chosen on the due day -> the day after
        ->and($snap(rccDate(8)))->toBe(rccDate(8))  // the day after a due day -> that day
        ->and($snap(rccDate(4)))->toBe(rccDate(8)); // mid-week -> the day after the next due day
});

it('keeps a daily change on the chosen day', function () {
    [$b, $ag] = rccAgreement('RC2');
    fltActAs($b);

    $this->getJson("/api/v1/rental-agreements/{$ag->id}/terms/preview?effective_from=".rccDate(3))
        ->assertOk()->assertJsonPath('data.effective_from', rccDate(3));
});

it('stores the same snapped date the preview returned', function () {
    $due = rccDate(7);
    [$b, $ag] = rccAgreement('RC3', ['frequency' => 'weekly', 'due_weekday' => rccIsoWeekday($due), 'amount' => 70000]);
    fltActAs($b);
    $preview = $this->getJson("/api/v1/rental-agreements/{$ag->id}/terms/preview?effective_from={$due}")->json('data.effective_from');

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/terms", ['effective_from' => $due, 'frequency' => 'weekly', 'amount' => 84000, 'due_weekday' => rccIsoWeekday($due)])
        ->assertCreated()->assertJsonPath('data.terms.1.effective_from', $preview)->assertJsonPath('data.terms.1.amount', 84000);

    expect(rccTerms($b, $ag))->toHaveCount(2);
});

it('refuses a change dated in the past, on an ended agreement, or not after the latest term', function () {
    [$b, $ag] = rccAgreement('RC4');
    fltActAs($b);
    $body = ['frequency' => 'daily', 'amount' => 12000];

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/terms", ['effective_from' => rccDate(-1)] + $body)
        ->assertStatus(422)->assertJsonValidationErrors('effective_from');

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/terms", ['effective_from' => rccDate(2)] + $body)->assertCreated();
    $this->postJson("/api/v1/rental-agreements/{$ag->id}/terms", ['effective_from' => rccDate(1)] + $body)
        ->assertStatus(422)->assertJsonValidationErrors('effective_from');

    [$b2, $ended] = rccAgreement('RC4E', [], 10, 2);
    fltActAs($b2);
    $this->postJson("/api/v1/rental-agreements/{$ended->id}/terms", ['effective_from' => rccDate(1)] + $body)
        ->assertStatus(422)->assertJsonPath('message', 'This agreement has ended.');
});

it('validates the new terms', function () {
    [$b, $ag] = rccAgreement('RC5');
    fltActAs($b);

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/terms", ['effective_from' => rccDate(1), 'frequency' => 'weekly', 'amount' => 70000])
        ->assertStatus(422)->assertJsonValidationErrors('due_weekday');
});

it('deletes a future term but not a started or the first one', function () {
    [$b, $ag] = rccAgreement('RC6');
    fltActAs($b);
    $first = rccTerms($b, $ag)[0];
    $future = $this->postJson("/api/v1/rental-agreements/{$ag->id}/terms", ['effective_from' => rccDate(3), 'frequency' => 'daily', 'amount' => 12000])
        ->json('data.terms.1.id');

    $this->deleteJson("/api/v1/rental-agreements/{$ag->id}/terms/{$first->id}")->assertStatus(422);
    $this->deleteJson("/api/v1/rental-agreements/{$ag->id}/terms/{$future}")->assertOk()->assertJsonCount(1, 'data.terms');

    $started = BusinessContext::run($b, fn () => $ag->terms()->create(['effective_from' => rccDate(-1), 'frequency' => 'daily', 'amount' => 11000, 'grace_days' => 0]));
    $this->deleteJson("/api/v1/rental-agreements/{$ag->id}/terms/{$started->id}")->assertStatus(422);
});

it('edits deposit and notes without a correction row', function () {
    [$b, $ag] = rccAgreement('RC7');
    fltActAs($b);

    $this->patchJson("/api/v1/rental-agreements/{$ag->id}", ['deposit_amount' => 50000, 'notes' => 'Cash deposit'])
        ->assertOk()->assertJsonPath('data.deposit_amount', 50000)->assertJsonPath('data.notes', 'Cash deposit');
    $this->patchJson("/api/v1/rental-agreements/{$ag->id}", ['deposit_amount' => -1])->assertStatus(422)->assertJsonValidationErrors('deposit_amount');

    expect(rccCorrections($b, $ag))->toBe([]);
});

// --- Corrections ------------------------------------------------------------

it('corrects a past amount, changing the ledger and writing one row', function () {
    [$b, $ag] = rccAgreement('RC8');
    fltActAs($b);
    $term = rccTerms($b, $ag)[0];
    $before = BusinessContext::run($b, fn () => RentLedger::for(RentalAgreement::find($ag->id))['totals']['due_to_date']);

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/corrections", ['reason' => 'Typed wrong amount', 'terms' => [['id' => $term->id, 'amount' => 12000]]])
        ->assertOk()->assertJsonPath('data.terms.0.amount', 12000);

    $after = BusinessContext::run($b, fn () => RentLedger::for(RentalAgreement::find($ag->id))['totals']['due_to_date']);
    expect($before)->toEqual(60000)->and($after)->toEqual(72000)
        ->and(rccCorrections($b, $ag))->toBe([['field' => 'amount', 'old_value' => '10000.00', 'new_value' => '12000.00', 'rental_term_id' => $term->id, 'reason' => 'Typed wrong amount']]);
});

it('writes one row per changed field, including starts_on, which moves the first term', function () {
    [$b, $ag] = rccAgreement('RC9');
    fltActAs($b);
    $term = rccTerms($b, $ag)[0];

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/corrections", [
        'reason' => 'Paper agreement says otherwise', 'starts_on' => rccDate(-6),
        'terms' => [['id' => $term->id, 'amount' => 11000, 'grace_days' => 2]],
    ])->assertOk()->assertJsonPath('data.starts_on', rccDate(-6))->assertJsonPath('data.terms.0.effective_from', rccDate(-6));

    $rows = rccCorrections($b, $ag);
    expect(array_column($rows, 'field'))->toEqualCanonicalizing(['starts_on', 'amount', 'grace_days'])
        ->and(collect($rows)->firstWhere('field', 'starts_on'))->toMatchArray(['old_value' => rccDate(-5), 'new_value' => rccDate(-6), 'rental_term_id' => null]);
});

it('refuses a correction that changes nothing', function () {
    [$b, $ag] = rccAgreement('RC10');
    fltActAs($b);
    $term = rccTerms($b, $ag)[0];

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/corrections", ['reason' => 'x', 'starts_on' => rccDate(-5), 'terms' => [['id' => $term->id, 'amount' => 10000, 'frequency' => 'daily']]])
        ->assertStatus(422)->assertJsonPath('message', 'Nothing to correct.');
    expect(rccCorrections($b, $ag))->toBe([]);
});

it('requires a reason and terms of this agreement', function () {
    [$b, $ag] = rccAgreement('RC11');
    [, $other] = rccAgreement('RC11B');
    fltActAs($b);
    $term = rccTerms($b, $ag)[0];
    $foreign = BusinessContext::run($b, fn () => RentalTerm::withoutGlobalScopes()->where('rental_agreement_id', $other->id)->value('id'));

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/corrections", ['terms' => [['id' => $term->id, 'amount' => 12000]]])
        ->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/rental-agreements/{$ag->id}/corrections", ['reason' => 'x', 'terms' => [['id' => $foreign ?? 999999, 'amount' => 12000]]])
        ->assertStatus(422)->assertJsonValidationErrors('terms.0.id');
});

it('switches weekly to daily when due_weekday is cleared, and refuses weekly without a weekday', function () {
    [$b, $ag] = rccAgreement('RC12', ['frequency' => 'weekly', 'due_weekday' => 6, 'amount' => 70000]);
    fltActAs($b);
    $term = rccTerms($b, $ag)[0];

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/corrections", ['reason' => 'Is daily', 'terms' => [['id' => $term->id, 'frequency' => 'daily', 'due_weekday' => null, 'amount' => 10000]]])
        ->assertOk()->assertJsonPath('data.terms.0.frequency', 'daily')->assertJsonPath('data.terms.0.due_weekday', null);
    expect(array_column(rccCorrections($b, $ag), 'field'))->toEqualCanonicalizing(['frequency', 'due_weekday', 'amount']);

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/corrections", ['reason' => 'Back to weekly', 'terms' => [['id' => $term->id, 'frequency' => 'weekly']]])
        ->assertStatus(422)->assertJsonValidationErrors('terms.0.due_weekday');
});

it('bounds a corrected start by the assignment start, today, the end and the second term', function () {
    [$b, $ag] = rccAgreement('RC13'); // assignment starts 7 days ago, agreement 5 days ago
    fltActAs($b);
    $post = fn (string $d) => $this->postJson("/api/v1/rental-agreements/{$ag->id}/corrections", ['reason' => 'x', 'starts_on' => $d]);

    $post(rccDate(-8))->assertStatus(422)->assertJsonValidationErrors('starts_on');
    $post(rccDate(1))->assertStatus(422)->assertJsonValidationErrors('starts_on');

    BusinessContext::run($b, fn () => $ag->terms()->create(['effective_from' => rccDate(-2), 'frequency' => 'daily', 'amount' => 11000, 'grace_days' => 0]));
    $post(rccDate(-2))->assertStatus(422)->assertJsonValidationErrors('starts_on');

    [$b2, $ended] = rccAgreement('RC13E', [], 10, 4);
    fltActAs($b2);
    $this->postJson("/api/v1/rental-agreements/{$ended->id}/corrections", ['reason' => 'x', 'starts_on' => rccDate(-3)])
        ->assertStatus(422)->assertJsonValidationErrors('starts_on');
    $this->postJson("/api/v1/rental-agreements/{$ended->id}/corrections", ['reason' => 'Allowed when ended', 'starts_on' => rccDate(-9)])->assertOk();
});

it('refuses changes and corrections to a user with only rent.view', function () {
    [$b, $ag] = rccAgreement('RC14');
    fltActAs($b, ['fleet.view', 'rent.view']);
    $term = rccTerms($b, $ag)[0];

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/terms", ['effective_from' => rccDate(1), 'frequency' => 'daily', 'amount' => 12000])->assertForbidden();
    $this->postJson("/api/v1/rental-agreements/{$ag->id}/corrections", ['reason' => 'x', 'terms' => [['id' => $term->id, 'amount' => 12000]]])->assertForbidden();
    $this->patchJson("/api/v1/rental-agreements/{$ag->id}", ['notes' => 'x'])->assertForbidden();
    $this->getJson("/api/v1/rental-agreements/{$ag->id}/terms/preview?effective_from=".rccDate(1))->assertForbidden();
});

it('hides another business agreement (404)', function () {
    [, $ag] = rccAgreement('RC15');
    [$mine] = rccAgreement('RC15B');
    fltActAs($mine);

    $this->patchJson("/api/v1/rental-agreements/{$ag->id}", ['notes' => 'x'])->assertNotFound();
});

// --- Monthly rent (17 Dec 2026) ---------------------------------------------

/** An offset of 10 days or more whose day of the month is 28 or less, so no month-end clamp is in play. */
function rccMonthlyDueOffset(): int
{
    for ($k = 10; $k < 20; $k++) {
        if ((int) substr(rccDate($k), 8, 2) <= 28) {
            return $k;
        }
    }

    return 10;
}

it('snaps a monthly change to the day after the due date', function () {
    $k = rccMonthlyDueOffset();
    $dueDay = (int) substr(rccDate($k), 8, 2);
    [$b, $ag] = rccAgreement('RCM1', ['frequency' => 'monthly', 'due_day' => $dueDay, 'amount' => 300000]);
    fltActAs($b);

    $snap = fn (string $d) => $this->getJson("/api/v1/rental-agreements/{$ag->id}/terms/preview?effective_from={$d}")->assertOk()->json('data.effective_from');

    expect($snap(rccDate($k)))->toBe(rccDate($k + 1))
        ->and($snap(rccDate($k + 1)))->toBe(rccDate($k + 1))
        ->and($snap(rccDate($k - 3)))->toBe(rccDate($k + 1));
});

it('changes daily rent to monthly from a future date', function () {
    [$b, $ag] = rccAgreement('RCM2');
    fltActAs($b);

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/terms", ['effective_from' => rccDate(3), 'frequency' => 'monthly', 'amount' => 300000, 'due_day' => 15])
        ->assertCreated()
        ->assertJsonPath('data.terms.1.frequency', 'monthly')
        ->assertJsonPath('data.terms.1.due_day', 15);
    $this->postJson("/api/v1/rental-agreements/{$ag->id}/terms", ['effective_from' => rccDate(40), 'frequency' => 'monthly', 'amount' => 300000])
        ->assertStatus(422)->assertJsonValidationErrors('due_day');
});

it('corrects daily to monthly with an audit row per field, and back to daily clears the due day', function () {
    [$b, $ag] = rccAgreement('RCM3');
    fltActAs($b);
    $term = rccTerms($b, $ag)[0];

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/corrections", ['reason' => 'Is monthly', 'terms' => [['id' => $term->id, 'frequency' => 'monthly']]])
        ->assertStatus(422)->assertJsonValidationErrors('terms.0.due_day');

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/corrections", ['reason' => 'Is monthly', 'terms' => [['id' => $term->id, 'frequency' => 'monthly', 'due_day' => 20, 'amount' => 300000]]])
        ->assertOk()->assertJsonPath('data.terms.0.frequency', 'monthly')->assertJsonPath('data.terms.0.due_day', 20);
    expect(array_column(rccCorrections($b, $ag), 'field'))->toEqualCanonicalizing(['frequency', 'due_day', 'amount']);

    $this->postJson("/api/v1/rental-agreements/{$ag->id}/corrections", ['reason' => 'Daily again', 'terms' => [['id' => $term->id, 'frequency' => 'daily', 'amount' => 10000]]])
        ->assertOk()->assertJsonPath('data.terms.0.frequency', 'daily')->assertJsonPath('data.terms.0.due_day', null);
});
