<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\RentalAgreement;
use App\Models\RentalCorrection;
use App\Models\RentPayment;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Services\Rent\RentOverview;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/* Vehicle V2, Task 6: rent list, agreement detail and fleet summary. */

require_once __DIR__.'/fleet_helpers.php';

function rlsDate(int $offsetDays): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->addDays($offsetDays)->toDateString();
}

function rlsDriver(Business $b, string $name, string $phone): Driver
{
    return BusinessContext::run($b, fn () => Driver::create(['full_name' => $name, 'phone' => $phone]));
}

/** A daily agreement from $startAgo days ago (to $endAgo days ago when given) with $paid already paid. */
function rlsAgreement(Business $b, Vehicle $v, Driver $d, int $startAgo, int $amount = 10000, int $paid = 0, ?int $endAgo = null): RentalAgreement
{
    return BusinessContext::run($b, function () use ($v, $d, $startAgo, $amount, $paid, $endAgo) {
        $ended = $endAgo !== null;
        $a = VehicleAssignment::create([
            'vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => rlsDate(-$startAgo),
            'ends_on' => $ended ? rlsDate(-$endAgo) : null, 'end_reason' => $ended ? 'x' : null,
        ]);
        if (! $ended) {
            $v->update(['status' => 'assigned']);
        }
        $ag = RentalAgreement::create([
            'vehicle_assignment_id' => $a->id, 'vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => rlsDate(-$startAgo),
            'ends_on' => $ended ? rlsDate(-$endAgo) : null, 'status' => $ended ? 'ended' : 'active', 'deposit_amount' => 0,
        ]);
        $ag->terms()->create(['effective_from' => rlsDate(-$startAgo), 'frequency' => 'daily', 'amount' => $amount, 'grace_days' => 0]);
        if ($paid > 0) {
            RentPayment::create(['rental_agreement_id' => $ag->id, 'driver_id' => $d->id, 'amount' => $paid, 'paid_on' => rlsDate(-$startAgo), 'payment_method' => 'cash', 'status' => 'approved', 'approved_at' => now(), 'receipt_no' => 'T-'.substr(uniqid('', true), -12)]);
        }

        return $ag;
    });
}

it('lists agreements sorted by arrears with their figures', function () {
    $b = fltBusiness();
    $t = fltType($b);
    // 6 days due (today counts) = 60,000; past-grace due = 50,000.
    $small = rlsAgreement($b, fltVehicle($b, $t, 'L1'), rlsDriver($b, 'Asha', '255711000001'), 5, paid: 40000);
    $big = rlsAgreement($b, fltVehicle($b, $t, 'L2'), rlsDriver($b, 'Baraka', '255711000002'), 5);
    $ahead = rlsAgreement($b, fltVehicle($b, $t, 'L3'), rlsDriver($b, 'Chausiku', '255711000003'), 5, paid: 70000);
    fltActAs($b);

    $res = $this->getJson('/api/v1/rental-agreements')->assertOk();
    expect(collect($res->json('data'))->pluck('id')->all())->toBe([$big->id, $small->id, $ahead->id]);
    $res->assertJsonPath('data.0.arrears', 50000)->assertJsonPath('data.0.due_to_date', 60000)
        ->assertJsonPath('data.0.vehicle.plate_number', 'L2')->assertJsonPath('data.0.driver.phone', '255711000002')
        ->assertJsonPath('data.0.current_term.amount', 10000)->assertJsonPath('data.0.current_term.frequency', 'daily')
        ->assertJsonPath('data.1.arrears', 10000)
        ->assertJsonPath('data.2.ahead', 10000)->assertJsonPath('data.2.arrears', 0)
        ->assertJsonPath('totals.arrears', 60000)->assertJsonPath('totals.ahead', 10000)->assertJsonPath('totals.drivers_behind', 2);
});

it('counts a driver with old ended arrears and a new vehicle once (Review Focus #5)', function () {
    $b = fltBusiness();
    $t = fltType($b);
    $d = rlsDriver($b, 'Daudi', '255711000004');
    // Ended: 20..10 days ago = 11 days = 110,000, paid 50,000 -> 60,000 arrears.
    $old = rlsAgreement($b, fltVehicle($b, $t, 'R1'), $d, 20, paid: 50000, endAgo: 10);
    // Active: from 9 days ago, paid 100,000 = all 10 days including today.
    $new = rlsAgreement($b, fltVehicle($b, $t, 'R2'), $d, 9, paid: 100000);
    fltActAs($b);

    $res = $this->getJson('/api/v1/rental-agreements?behind=1')->assertOk();
    expect(collect($res->json('data'))->pluck('id')->all())->toBe([$old->id]);
    $res->assertJsonPath('data.0.arrears', 60000)->assertJsonPath('data.0.status', 'ended')
        ->assertJsonPath('totals.drivers_behind', 1)->assertJsonPath('totals.arrears_from_ended', 60000);

    $all = $this->getJson('/api/v1/rental-agreements?status=all')->assertOk();
    expect($all->json('data'))->toHaveCount(2)->and($all->json('totals.drivers_behind'))->toBe(1);
    $this->getJson('/api/v1/rental-agreements?status=active')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $new->id)->assertJsonPath('data.0.arrears', 0);
});

it('lists open assignments without an agreement', function () {
    $b = fltBusiness();
    $t = fltType($b);
    $v1 = fltVehicle($b, $t, 'W1');
    $d1 = rlsDriver($b, 'Eliya', '255711000005');
    $bare = BusinessContext::run($b, fn () => VehicleAssignment::create(['vehicle_id' => $v1->id, 'driver_id' => $d1->id, 'starts_on' => rlsDate(-3)]));
    rlsAgreement($b, fltVehicle($b, $t, 'W2'), rlsDriver($b, 'Faraji', '255711000006'), 3);
    fltActAs($b);

    $this->getJson('/api/v1/rental-agreements')->assertOk()
        ->assertJsonCount(1, 'without_agreement')
        ->assertJsonPath('without_agreement.0.assignment_id', $bare->id)
        ->assertJsonPath('without_agreement.0.vehicle.plate_number', 'W1')
        ->assertJsonPath('without_agreement.0.driver.full_name', 'Eliya');
});

it('searches by plate, driver name and phone', function () {
    $b = fltBusiness();
    $t = fltType($b);
    $hit = rlsAgreement($b, fltVehicle($b, $t, 'MC123'), rlsDriver($b, 'Gaudensia', '255711000007'), 3);
    rlsAgreement($b, fltVehicle($b, $t, 'T999'), rlsDriver($b, 'Hamisi', '255711000008'), 3);
    fltActAs($b);

    foreach (['mc 1', 'gauden', '0711000007'] as $q) {
        $this->getJson('/api/v1/rental-agreements?search='.urlencode($q))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $hit->id);
    }
});

it('shows an agreement with terms, corrections, schedule and payments', function () {
    $b = fltBusiness();
    $ag = rlsAgreement($b, fltVehicle($b, fltType($b), 'S1'), rlsDriver($b, 'Imani', '255711000009'), 2, paid: 10000);
    $user = fltActAs($b);
    BusinessContext::run($b, function () use ($ag, $user) {
        $future = $ag->terms()->create(['effective_from' => rlsDate(3), 'frequency' => 'daily', 'amount' => 12000, 'grace_days' => 0]);
        RentalCorrection::create(['rental_agreement_id' => $ag->id, 'rental_term_id' => $future->id, 'field' => 'amount', 'old_value' => '11000.00', 'new_value' => '12000.00', 'reason' => 'Typo', 'corrected_by' => $user->id]);
        RentPayment::create(['rental_agreement_id' => $ag->id, 'driver_id' => $ag->driver_id, 'amount' => 500, 'paid_on' => rlsDate(0), 'payment_method' => 'cash', 'voided_at' => now(), 'void_reason' => 'x', 'status' => 'approved', 'approved_at' => now(), 'receipt_no' => 'T-'.substr(uniqid('', true), -12)]);
    });

    $res = $this->getJson("/api/v1/rental-agreements/{$ag->id}")->assertOk()
        ->assertJsonPath('data.id', $ag->id)
        ->assertJsonPath('data.assignment.starts_on', rlsDate(-2))
        ->assertJsonPath('data.terms.0.can_delete', false)
        ->assertJsonPath('data.terms.1.can_delete', true)
        ->assertJsonPath('data.corrections.0.reason', 'Typo')
        ->assertJsonPath('data.corrections.0.corrected_by.id', $user->id)
        ->assertJsonPath('data.schedule.0.start', rlsDate(0))   // newest first
        ->assertJsonPath('data.schedule.2.status', 'paid')
        ->assertJsonPath('data.due_to_date', 30000)->assertJsonPath('data.paid', 10000);
    expect($res->json('data.payments'))->toHaveCount(2)->and($res->json('data.payments.0.void_reason'))->toBe('x');
});

it('adds rent to the fleet summary only for rent.view', function () {
    $b = fltBusiness();
    $d = rlsDriver($b, 'Juma', '255711000010');
    rlsAgreement($b, fltVehicle($b, fltType($b), 'F1'), $d, 4, paid: 0, endAgo: 2); // 3 days, all past
    fltActAs($b);
    $this->getJson('/api/v1/vehicles/summary')->assertOk()
        ->assertJsonPath('data.rent', ['total_arrears' => 30000, 'arrears_from_ended' => 30000, 'drivers_behind' => 1]);

    fltActAs($b, ['fleet.view']);
    $this->getJson('/api/v1/vehicles/summary')->assertOk()->assertJsonPath('data.rent', null);
    $this->getJson('/api/v1/rental-agreements')->assertForbidden();
});

it('hides another business agreement (404)', function () {
    $other = fltBusiness();
    $ag = rlsAgreement($other, fltVehicle($other, fltType($other), 'X1'), rlsDriver($other, 'K', '255711000011'), 2);
    fltActAs(fltBusiness());

    $this->getJson("/api/v1/rental-agreements/{$ag->id}")->assertNotFound();
});

it('lists with a fixed number of queries for 1 or 5 agreements', function () {
    $count = function (int $n): int {
        $b = fltBusiness();
        $t = fltType($b);
        for ($i = 0; $i < $n; $i++) {
            rlsAgreement($b, fltVehicle($b, $t, "Q{$n}X{$i}"), rlsDriver($b, "D{$i}", '2557120000'.$n.$i), 3);
        }

        return BusinessContext::run($b, function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(RentOverview::class)->list([]);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        });
    };

    expect($count(5))->toBe($count(1));
});
