<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\RentalAgreement;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Fleet\AssignmentService;
use App\Services\Fleet\FleetFinance;
use App\Services\Rent\RentReconciliations;
use App\Support\BusinessContext;
use Carbon\Carbon;

/* Vehicle V6: dashboard and reports. */

require_once __DIR__.'/fleet_helpers.php';

function v6Date(int $offsetDays): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->addDays($offsetDays)->toDateString();
}

/** A daily 10,000 agreement on a new vehicle that started $ago days ago (grace 0). */
function v6Agreement(Business $b, string $plate, int $ago, string $driver = 'Asha'): RentalAgreement
{
    $v = fltVehicle($b, fltType($b), $plate);
    $admin = BusinessContext::run($b, fn () => User::factory()->admin()->create(['business_id' => $b->id]));

    return BusinessContext::run($b, function () use ($v, $ago, $admin, $driver) {
        $d = Driver::create(['full_name' => $driver.' '.uniqid(), 'phone' => '0712 345 678']);
        $a = app(AssignmentService::class)->assign($v, $d, Carbon::parse(v6Date(-$ago), 'Africa/Dar_es_Salaam'), $admin);
        $ag = RentalAgreement::create([
            'vehicle_assignment_id' => $a->id, 'vehicle_id' => $v->id, 'driver_id' => $d->id,
            'starts_on' => v6Date(-$ago), 'status' => 'active', 'deposit_amount' => 0,
        ]);
        $ag->terms()->create(['effective_from' => v6Date(-$ago), 'frequency' => 'daily', 'amount' => 10000, 'grace_days' => 0]);

        return $ag;
    });
}

function v6Pay(RentalAgreement $ag, int $amount, int $daysAgo = 0): void
{
    test()->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $ag->id, 'amount' => $amount, 'paid_on' => v6Date(-$daysAgo), 'payment_method' => 'cash'])->assertCreated();
}

function v6Expense(int $vehicleId, int $amount, string $borneBy = 'business'): void
{
    test()->postJson('/api/v1/vehicle-expenses', ['vehicle_id' => $vehicleId, 'category' => 'repair', 'amount' => $amount, 'spent_on' => v6Date(0), 'description' => 'x', 'borne_by' => $borneBy])->assertCreated();
}

it('shows money, spending, surplus and vehicles that agree with the rent page and reconciliation', function () {
    $b = fltBusiness();
    $ag = v6Agreement($b, 'DB1', 4);
    fltActAs($b);
    v6Pay($ag, 20000);
    v6Expense($ag->vehicle_id, 5000);
    v6Expense($ag->vehicle_id, 3000, 'driver'); // the driver's cost: not the business's

    $from = v6Date(-4);
    $to = v6Date(0);
    $res = $this->getJson("/api/v1/vehicle-dashboard?from={$from}&to={$to}")->assertOk();
    $expected = BusinessContext::run($b, fn () => RentReconciliations::figures($from, $to)['expected']);
    $arrears = $this->getJson('/api/v1/rental-agreements')->json('totals.arrears');

    expect($res->json('data.money.expected'))->toEqual($expected)
        ->and($res->json('data.money.collected'))->toEqual(20000)
        ->and($res->json('data.money.arrears'))->toEqual($arrears)
        ->and($res->json('data.spending.expenses'))->toEqual(5000)
        ->and($res->json('data.surplus'))->toEqual(15000)
        ->and($res->json('data.fleet.by_status.assigned'))->toBe(1)
        ->and($res->json('data.vehicles.0'))->toMatchArray(['collected' => 20000, 'expenses' => 5000, 'net' => 15000])
        ->and($res->json('data.trend'))->toHaveCount(6)
        ->and(end($res->json()['data']['trend'])['collected'])->toEqual(20000);
});

it('leaves out what the user may not see', function () {
    $b = fltBusiness();
    v6Agreement($b, 'DB2', 2);

    fltActAs($b, ['rent.view']);
    $this->getJson('/api/v1/vehicle-dashboard')->assertOk()
        ->assertJsonPath('data.spending', null)->assertJsonPath('data.surplus', null)->assertJsonPath('data.vehicles', null)
        ->assertJsonPath('data.trend.0.expenses', null)->assertJsonPath('data.todo.open_incidents', null);
    expect($this->getJson('/api/v1/vehicle-dashboard')->json('data.money'))->not->toBeNull();

    fltActAs($b, ['fleet.view']);
    $this->getJson('/api/v1/vehicle-dashboard')->assertOk()
        ->assertJsonPath('data.money', null)->assertJsonPath('data.vehicles', null)->assertJsonPath('data.trend.0.collected', null)
        ->assertJsonPath('data.todo.pending_payments', null);

    fltActAs($b, ['users.manage']);
    $this->getJson('/api/v1/vehicle-dashboard')->assertForbidden();

    fltActAs($b);
    $this->getJson('/api/v1/vehicle-dashboard?to='.v6Date(1))->assertStatus(422)->assertJsonPath('errors.to.0', 'The period cannot end after today.');
    $this->getJson('/api/v1/vehicle-dashboard?from='.v6Date(0).'&to='.v6Date(-1))->assertStatus(422);
});

it('credits a payment to the vehicle the driver had on the payment date', function () {
    $b = fltBusiness();
    $ag = v6Agreement($b, 'AT1', 5);
    $other = fltVehicle($b, fltType($b), 'AT2');
    fltActAs($b);
    v6Pay($ag, 7000, 3);
    $this->postJson("/api/v1/rental-agreements/{$ag->id}/replace-vehicle", ['vehicle_id' => $other->id, 'changed_on' => v6Date(-1), 'reason' => 'Swap'])->assertOk();
    v6Pay($ag, 9000, 0);

    $byVehicle = BusinessContext::run($b, fn () => FleetFinance::collectedByVehicle(v6Date(-5), v6Date(0)));
    // Per-vehicle amounts; the order of the keys is not part of the contract.
    ksort($byVehicle);
    $expected = [$ag->vehicle_id => 7000.0, $other->id => 9000.0];
    ksort($expected);
    expect($byVehicle)->toBe($expected);

    $rows = $this->getJson('/api/v1/vehicle-reports/collections?from='.v6Date(-5).'&to='.v6Date(0))->json('data.rows');
    expect(array_column($rows, 'vehicle'))->toBe(['AT1', 'AT2']);
    $this->getJson('/api/v1/vehicle-reports/collections?from='.v6Date(-5).'&to='.v6Date(0).'&vehicle_id='.$other->id)
        ->assertJsonCount(1, 'data.rows')->assertJsonPath('data.totals.amount', 9000);
});

it('ages arrears into buckets that add up to the arrears', function () {
    $b = fltBusiness();
    $ag = v6Agreement($b, 'AG1', 40);
    fltActAs($b);

    $row = BusinessContext::run($b, fn () => FleetFinance::aging())[0];
    expect($row['buckets'])->toBe(['1-7' => 70000.0, '8-30' => 230000.0, '31-60' => 100000.0, '60+' => 0.0])
        ->and($row['total'])->toEqual(400000)
        ->and($row['oldest_due_on'])->toBe(v6Date(-40));

    $this->getJson('/api/v1/vehicle-reports/arrears')->assertOk()
        ->assertJsonPath('data.totals.total', 400000)->assertJsonPath('data.rows.0.vehicle', 'AG1');
});

it('builds a driver statement with a balance brought forward and a running balance', function () {
    $b = fltBusiness();
    $ag = v6Agreement($b, 'ST1', 4);
    fltActAs($b);
    v6Pay($ag, 10000, 3);
    v6Pay($ag, 15000, 0);

    $data = $this->getJson('/api/v1/vehicle-reports/driver-statement?driver_id='.$ag->driver_id.'&from='.v6Date(-2).'&to='.v6Date(0))->assertOk()->json('data');
    expect($data['rows'][0])->toMatchArray(['description' => 'Balance brought forward', 'balance' => 10000])  // 20,000 due − 10,000 paid
        ->and(array_column($data['rows'], 'balance'))->toBe([10000, 20000, 30000, 40000, 25000])
        ->and($data['totals'])->toBe(['due' => 30000, 'paid' => 15000, 'balance' => 25000]);

    $this->getJson('/api/v1/vehicle-reports/driver-statement')->assertStatus(422)->assertJsonPath('errors.driver_id.0', 'Choose the driver.');
});

it('downloads every report as CSV with a BOM and totals, and as PDF', function () {
    $b = fltBusiness();
    $ag = v6Agreement($b, 'DL1', 3);
    fltActAs($b);
    v6Pay($ag, 12500);
    v6Expense($ag->vehicle_id, 4000);

    foreach (['collections', 'arrears', 'expenses', 'profitability'] as $report) {
        $csv = $this->get("/api/v1/vehicle-reports/{$report}?format=csv")->assertOk();
        expect($csv->headers->get('Content-Type'))->toContain('text/csv')
            ->and(substr($csv->getContent(), 0, 3))->toBe("\xEF\xBB\xBF")
            ->and($csv->headers->get('Content-Disposition'))->toContain("{$report}-");
        $pdf = $this->get("/api/v1/vehicle-reports/{$report}?format=pdf")->assertOk();
        expect(substr($pdf->getContent(), 0, 4))->toBe('%PDF');
    }

    $lines = explode("\n", trim(substr($this->get('/api/v1/vehicle-reports/collections?format=csv')->getContent(), 3)));
    expect($lines[0])->toBe('Date,Receipt,Driver,Vehicle,Method,Reference,Amount')
        ->and(end($lines))->toBe('Total,,,,,,12500');

    $this->get('/api/v1/vehicle-reports/driver-statement?format=pdf&driver_id='.$ag->driver_id)->assertOk();
    $this->getJson('/api/v1/vehicle-reports/nope')->assertNotFound();
});

it('checks each report permission and keeps data per business', function () {
    $b1 = fltBusiness();
    $b2 = fltBusiness();
    $ag = v6Agreement($b1, 'PM1', 2);
    fltActAs($b1);
    v6Pay($ag, 5000);

    fltActAs($b1, ['rent.view']);
    $this->getJson('/api/v1/vehicle-reports/collections')->assertOk();
    $this->getJson('/api/v1/vehicle-reports/expenses')->assertForbidden();
    $this->getJson('/api/v1/vehicle-reports/profitability')->assertForbidden();
    fltActAs($b1, ['fleet.view']);
    $this->getJson('/api/v1/vehicle-reports/expenses')->assertOk();
    $this->getJson('/api/v1/vehicle-reports/arrears')->assertForbidden();

    fltActAs($b2);
    $this->getJson('/api/v1/vehicle-reports/collections')->assertOk()->assertJsonCount(0, 'data.rows');
    $this->getJson('/api/v1/vehicle-reports/driver-statement?driver_id='.$ag->driver_id)->assertStatus(422)->assertJsonPath('errors.driver_id.0', 'The selected driver is invalid.');
    expect(BusinessContext::run($b2, fn () => Vehicle::count()))->toBe(0);
});

it('quotes CSV text that would start a formula', function () {
    $b = fltBusiness();
    $ag = v6Agreement($b, 'CS1', 1);
    fltActAs($b);
    $this->postJson('/api/v1/vehicle-expenses', ['vehicle_id' => $ag->vehicle_id, 'category' => 'other', 'amount' => 100, 'spent_on' => v6Date(0), 'description' => '=HYPERLINK("x")'])->assertCreated();

    $body = $this->get('/api/v1/vehicle-reports/expenses?format=csv')->getContent();
    expect($body)->toContain("\"'=HYPERLINK(\"\"x\"\")\"");
});
