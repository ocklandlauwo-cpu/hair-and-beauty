<?php

use App\Models\Business;
use App\Models\RentalAgreement;
use App\Services\Rent\RentLedger;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;

/* Vehicle V2, Task 2: RentLedger reads terms, payments and paused days (vehicle_status_changes in Dar time). */

function ldgBusiness(): Business
{
    return Business::create(['name' => 'Ledger Test', 'slug' => 'ledger-test-'.uniqid(), 'owner_name' => 'Owner', 'industry' => 'vehicle', 'business_type' => 'vehicle']);
}

/** Daily-rent agreement (10,000/day from 2026-11-01) with its vehicle; returns the agreement. */
function ldgAgreement(array $term = [], array $agreement = []): RentalAgreement
{
    static $n = 0;
    $n++;
    $type = DB::table('vehicle_types')->insertGetId(['name' => "LT{$n}-".uniqid(), 'created_at' => now(), 'updated_at' => now()]);
    $vehicle = DB::table('vehicles')->insertGetId(['vehicle_type_id' => $type, 'plate_number' => "L{$n}".uniqid(), 'created_at' => now(), 'updated_at' => now()]);
    $driver = DB::table('drivers')->insertGetId(['full_name' => "LD{$n}", 'phone' => '2557'.str_pad((string) random_int(0, 99999999), 8, '0'), 'created_at' => now(), 'updated_at' => now()]);
    $assignment = DB::table('vehicle_assignments')->insertGetId(['vehicle_id' => $vehicle, 'driver_id' => $driver, 'starts_on' => '2026-11-01', 'created_at' => now(), 'updated_at' => now()]);
    $id = DB::table('rental_agreements')->insertGetId(array_merge([
        'vehicle_assignment_id' => $assignment, 'vehicle_id' => $vehicle, 'driver_id' => $driver,
        'starts_on' => '2026-11-01', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ], $agreement));
    DB::table('rental_terms')->insert(array_merge([
        'rental_agreement_id' => $id, 'effective_from' => '2026-11-01', 'frequency' => 'daily',
        'amount' => 10000, 'due_weekday' => null, 'grace_days' => 0, 'created_at' => now(), 'updated_at' => now(),
    ], $term));

    return RentalAgreement::findOrFail($id);
}

function ldgStatus(RentalAgreement $a, string $to, string $utc, ?string $from = null): void
{
    DB::table('vehicle_status_changes')->insert(['vehicle_id' => $a->vehicle_id, 'from_status' => $from, 'to_status' => $to, 'created_at' => $utc]);
}

function ldgPay(RentalAgreement $a, int $amount, array $over = []): void
{
    DB::table('rent_payments')->insert(array_merge([
        'rental_agreement_id' => $a->id, 'driver_id' => $a->driver_id, 'amount' => $amount, 'paid_on' => '2026-11-02',
        'payment_method' => 'cash', 'created_at' => now(), 'updated_at' => now(),
        // V3: only approved payments count (approved rows carry a receipt number).
        'status' => 'approved', 'approved_at' => now(), 'receipt_no' => 'T-'.substr(uniqid('', true), -12),
    ], $over));
}

/** @return array<string, string> date => status */
function ldgStatuses(array $ledger): array
{
    return array_column($ledger['periods'], 'status', 'start');
}

it('same_day_enter_leave_is_paused', function () {
    BusinessContext::run(ldgBusiness(), function () {
        $a = ldgAgreement();
        ldgStatus($a, 'maintenance', '2026-11-03 06:00:00', 'assigned'); // 09:00 Dar
        ldgStatus($a, 'assigned', '2026-11-03 12:00:00', 'maintenance'); // 15:00 Dar

        $l = RentLedger::for($a, '2026-11-05');

        expect(ldgStatuses($l))->toBe(['2026-11-01' => 'unpaid', '2026-11-02' => 'unpaid', '2026-11-03' => 'paused', '2026-11-04' => 'unpaid', '2026-11-05' => 'unpaid'])
            ->and($l['periods'][2])->toMatchArray(['paused_days' => 1, 'due' => 0.0])
            ->and($l['totals']['due_to_date'])->toBe(40000.0);
    });
});

it('late_evening_utc_change_counts_dar_date', function () {
    BusinessContext::run(ldgBusiness(), function () {
        $a = ldgAgreement();
        ldgStatus($a, 'accident', '2026-11-02 20:30:00', 'assigned'); // 23:30 Dar on the 2nd
        ldgStatus($a, 'assigned', '2026-11-02 20:45:00', 'accident'); // 23:45 Dar, still the 2nd

        $l = RentLedger::for($a, '2026-11-04');

        expect(ldgStatuses($l))->toBe(['2026-11-01' => 'unpaid', '2026-11-02' => 'paused', '2026-11-03' => 'unpaid', '2026-11-04' => 'unpaid']);
    });
});

it('pauses through the Dar date a status ends on', function () {
    BusinessContext::run(ldgBusiness(), function () {
        $a = ldgAgreement();
        ldgStatus($a, 'maintenance', '2026-11-02 20:30:00', 'assigned'); // 23:30 Dar on the 2nd
        ldgStatus($a, 'assigned', '2026-11-03 05:00:00', 'maintenance'); // 08:00 Dar on the 3rd

        expect(ldgStatuses(RentLedger::for($a, '2026-11-04')))->toBe(['2026-11-01' => 'unpaid', '2026-11-02' => 'paused', '2026-11-03' => 'paused', '2026-11-04' => 'unpaid']);
    });
});

it('status_before_range_carries_in', function () {
    BusinessContext::run(ldgBusiness(), function () {
        $a = ldgAgreement();
        ldgStatus($a, 'maintenance', '2026-10-20 08:00:00', 'available');
        ldgStatus($a, 'assigned', '2026-11-02 10:00:00', 'maintenance'); // 13:00 Dar on the 2nd

        expect(ldgStatuses(RentLedger::for($a, '2026-11-03')))->toBe(['2026-11-01' => 'paused', '2026-11-02' => 'paused', '2026-11-03' => 'unpaid']);
    });
});

it('keeps paused through today when the vehicle is still in the garage', function () {
    BusinessContext::run(ldgBusiness(), function () {
        $a = ldgAgreement();
        ldgStatus($a, 'maintenance', '2026-11-02 07:00:00', 'assigned');

        expect(ldgStatuses(RentLedger::for($a, '2026-11-04')))->toBe(['2026-11-01' => 'unpaid', '2026-11-02' => 'paused', '2026-11-03' => 'paused', '2026-11-04' => 'paused']);
    });
});

it('ignores voided payments and reports money in shillings', function () {
    BusinessContext::run(ldgBusiness(), function () {
        $a = ldgAgreement();
        ldgPay($a, 15000);
        ldgPay($a, 5000, ['paid_on' => '2026-11-03']);
        ldgPay($a, 30000, ['voided_at' => now(), 'void_reason' => 'typo']);

        $l = RentLedger::for($a, '2026-11-04');

        expect($l['totals'])->toBe(['due_to_date' => 40000.0, 'paid' => 20000.0, 'arrears' => 10000.0, 'credit' => 0.0, 'days_overdue' => 1, 'oldest_unpaid_due_on' => '2026-11-03'])
            ->and($l['periods'][0])->toMatchArray(['term_id' => $a->terms()->value('id'), 'due' => 10000.0, 'paid' => 10000.0, 'status' => 'paid']);
    });
});

it('stops an ended agreement at its end date', function () {
    BusinessContext::run(ldgBusiness(), function () {
        $a = ldgAgreement([], ['ends_on' => '2026-11-03', 'status' => 'ended']);

        $l = RentLedger::for($a, '2026-11-10');

        expect($l['periods'])->toHaveCount(3)
            ->and($l['totals']['arrears'])->toBe(30000.0);
    });
});

it('runs forMany in a fixed number of queries', function () {
    BusinessContext::run(ldgBusiness(), function () {
        $make = function (int $n) {
            $ids = [];
            for ($i = 0; $i < $n; $i++) {
                $a = ldgAgreement();
                ldgPay($a, 10000);
                ldgStatus($a, 'maintenance', '2026-11-02 07:00:00', 'assigned');
                $ids[] = $a->id;
            }

            return RentalAgreement::whereIn('id', $ids)->get();
        };
        $count = function ($agreements) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $result = RentLedger::forMany($agreements, '2026-11-04');
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$queries, $result];
        };

        [$one, $r1] = $count($make(1));
        [$five, $r5] = $count($make(5));

        expect($five)->toBe($one)
            ->and($one)->toBeLessThanOrEqual(5) // terms, payments, vehicle changes, suspensions, status changes
            ->and($r5)->toHaveCount(5)
            ->and(array_column(array_column($r5, 'totals'), 'paid'))->toBe([10000.0, 10000.0, 10000.0, 10000.0, 10000.0]);
    });
});
