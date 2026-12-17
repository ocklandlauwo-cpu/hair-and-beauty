<?php

use App\Models\Business;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/fleet_helpers.php';

/* Vehicle V2, Task 1: rent tables (RLS, CHECKs, unique indexes) and the four Rent permission keys. */

const RENT_TABLES = ['rental_agreements', 'rental_terms', 'rental_corrections', 'rent_payments'];

function rentBusiness(): Business
{
    return Business::create(['name' => 'Rent Test', 'slug' => 'rent-test-'.uniqid(), 'owner_name' => 'Owner', 'industry' => 'vehicle', 'business_type' => 'vehicle']);
}

function rentRolledBack(Business $b, callable $fn): mixed
{
    return BusinessContext::run($b, function () use ($fn) {
        DB::beginTransaction();
        try {
            return $fn();
        } finally {
            DB::rollBack();
        }
    });
}

function rentFails(callable $fn): void
{
    DB::beginTransaction();
    try {
        expect($fn)->toThrow(QueryException::class);
    } finally {
        DB::rollBack();
    }
}

/** @return array{assignment:int, vehicle:int, driver:int} */
function rentAssignment(): array
{
    static $n = 0;
    $n++;
    $vehicle = DB::table('vehicles')->insertGetId(['vehicle_type_id' => DB::table('vehicle_types')->insertGetId(['name' => "T{$n}", 'created_at' => now(), 'updated_at' => now()]), 'plate_number' => "R{$n}XYZ", 'created_at' => now(), 'updated_at' => now()]);
    $driver = DB::table('drivers')->insertGetId(['full_name' => "D{$n}", 'phone' => '2556000000'.$n, 'created_at' => now(), 'updated_at' => now()]);
    $assignment = DB::table('vehicle_assignments')->insertGetId(['vehicle_id' => $vehicle, 'driver_id' => $driver, 'starts_on' => '2026-01-01', 'created_at' => now(), 'updated_at' => now()]);

    return compact('assignment', 'vehicle', 'driver');
}

function rentAgreement(array $a, array $over = []): int
{
    return DB::table('rental_agreements')->insertGetId(array_merge([
        'vehicle_assignment_id' => $a['assignment'], 'vehicle_id' => $a['vehicle'], 'driver_id' => $a['driver'],
        'starts_on' => '2026-01-01', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ], $over));
}

function rentTerm(int $agreementId, array $over = []): int
{
    return DB::table('rental_terms')->insertGetId(array_merge([
        'rental_agreement_id' => $agreementId, 'effective_from' => '2026-01-01', 'frequency' => 'weekly',
        'amount' => 70000, 'due_weekday' => 6, 'created_at' => now(), 'updated_at' => now(),
    ], $over));
}

function rentPayment(int $agreementId, int $driverId, array $over = []): int
{
    return DB::table('rent_payments')->insertGetId(array_merge([
        'rental_agreement_id' => $agreementId, 'driver_id' => $driverId, 'amount' => 1000, 'paid_on' => '2026-01-05',
        'payment_method' => 'cash', 'created_at' => now(), 'updated_at' => now(),
    ], $over));
}

it('keeps every rent table tenant-isolated', function () {
    $a = rentBusiness();
    $b = rentBusiness();

    $ids = BusinessContext::run($a, function () use ($a) {
        $x = rentAssignment();
        $ag = rentAgreement($x);
        $t = rentTerm($ag);
        $c = DB::table('rental_corrections')->insertGetId(['rental_agreement_id' => $ag, 'rental_term_id' => $t, 'field' => 'amount', 'old_value' => '1', 'new_value' => '2', 'reason' => 'typo', 'created_at' => now()]);
        $p = rentPayment($ag, $x['driver']);
        expect((int) DB::table('rental_agreements')->where('id', $ag)->value('business_id'))->toBe($a->id);

        return ['rental_agreements' => $ag, 'rental_terms' => $t, 'rental_corrections' => $c, 'rent_payments' => $p];
    });

    // No manual cleanup: Feature tests run in a rolled-back transaction, and rent payments and
    // corrections cannot be deleted anyway (append-only triggers).
    BusinessContext::run($b, function () use ($ids) {
        foreach ($ids as $table => $id) {
            expect(DB::table($table)->where('id', $id)->exists())->toBeFalse("{$table} leaked across businesses");
        }
    });
    BusinessContext::run($a, function () use ($ids) {
        foreach ($ids as $table => $id) {
            expect(DB::table($table)->where('id', $id)->exists())->toBeTrue();
        }
    });
});

it('enforces term frequency, due weekday, grace and amount rules', function () {
    rentRolledBack(rentBusiness(), function () {
        $ag = rentAgreement(rentAssignment());
        rentTerm($ag);
        rentTerm($ag, ['effective_from' => '2026-02-01', 'frequency' => 'daily', 'due_weekday' => null]);

        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-03-01', 'due_weekday' => null]));
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-03-01', 'frequency' => 'daily', 'due_weekday' => 3]));
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-03-01', 'due_weekday' => 8]));
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-03-01', 'due_weekday' => 0]));
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-03-01', 'grace_days' => 31]));
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-03-01', 'grace_days' => -1]));
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-03-01', 'amount' => 0]));
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-03-01', 'frequency' => 'monthly']));
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-01-01']));
        rentTerm($ag, ['effective_from' => '2026-03-01', 'grace_days' => 30]);

        // Monthly (17 Dec 2026): due_day 1-31 only, and only for monthly.
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-04-01', 'frequency' => 'monthly', 'due_weekday' => null]));
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-04-01', 'frequency' => 'monthly', 'due_weekday' => null, 'due_day' => 0]));
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-04-01', 'frequency' => 'monthly', 'due_weekday' => null, 'due_day' => 32]));
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-04-01', 'due_day' => 15]));
        rentFails(fn () => rentTerm($ag, ['effective_from' => '2026-04-01', 'frequency' => 'daily', 'due_weekday' => null, 'due_day' => 15]));
        rentTerm($ag, ['effective_from' => '2026-04-01', 'frequency' => 'monthly', 'due_weekday' => null, 'due_day' => 31]);
    });
});

it('allows only one rent agreement per assignment', function () {
    rentRolledBack(rentBusiness(), function () {
        $x = rentAssignment();
        rentAgreement($x);
        rentFails(fn () => rentAgreement($x));
    });
});

it('ties agreement status to ends_on and rejects bad dates and deposits', function () {
    rentRolledBack(rentBusiness(), function () {
        $x = rentAssignment();
        rentFails(fn () => rentAgreement($x, ['status' => 'ended']));
        rentFails(fn () => rentAgreement($x, ['status' => 'active', 'ends_on' => '2026-02-01']));
        rentFails(fn () => rentAgreement($x, ['status' => 'bogus']));
        rentFails(fn () => rentAgreement($x, ['status' => 'ended', 'ends_on' => '2025-12-31']));
        rentFails(fn () => rentAgreement($x, ['deposit_amount' => -1]));
        rentAgreement($x, ['status' => 'ended', 'ends_on' => '2026-02-01', 'deposit_amount' => 5000]);
    });
});

it('keeps a payment reference unique case-insensitively among non-voided payments', function () {
    rentRolledBack(rentBusiness(), function () {
        $x = rentAssignment();
        $ag = rentAgreement($x);
        $first = rentPayment($ag, $x['driver'], ['reference' => 'ABC1']);
        rentFails(fn () => rentPayment($ag, $x['driver'], ['reference' => 'abc1']));
        rentPayment($ag, $x['driver']);
        rentPayment($ag, $x['driver']);

        rentFails(fn () => rentPayment($ag, $x['driver'], ['amount' => 0]));
        rentFails(fn () => rentPayment($ag, $x['driver'], ['voided_at' => now()]));
        rentFails(fn () => rentPayment($ag, $x['driver'], ['void_reason' => 'x']));

        DB::table('rent_payments')->where('id', $first)->update(['voided_at' => now(), 'void_reason' => 'mistake']);
        rentPayment($ag, $x['driver'], ['reference' => 'abc1']);
        expect(DB::table('rent_payments')->count())->toBe(4);
    });
});

it('gives vehicle admins the five Rent keys and never retail admins', function () {
    $keys = ['rent.view', 'rent.manage', 'payments.record', 'payments.approve', 'payments.void'];
    $labels = ['View rent, payments and arrears', 'Set, change and correct rent agreements', 'Record rent payments', 'Approve or reject rent payments', 'Void rent payments'];
    foreach ($keys as $i => $key) {
        expect(Permissions::ALL[$key]['group'])->toBe('Rent')
            ->and(Permissions::ALL[$key]['label'])->toBe($labels[$i])
            ->and(Permissions::ALL[$key]['allowed_bases'])->toBe(['admin'])
            ->and(Permissions::ALL[$key]['types'])->toBe(['vehicle'])
            ->and(Permissions::DEFAULTS['admin'])->toContain($key);
    }
    expect(Permissions::GROUPS)->toContain('Rent');

    $vehicle = fltBusiness();
    fltActAs($vehicle);
    $perms = $this->getJson('/api/v1/auth/me')->assertOk()->json('data.permissions');
    expect(array_intersect($keys, $perms))->toBe($keys);

    $retail = Permissions::keysForType('retail');
    foreach ($keys as $key) {
        expect($retail)->not->toContain($key);
    }
});
