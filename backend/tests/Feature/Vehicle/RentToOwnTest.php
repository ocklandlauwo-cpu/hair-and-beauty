<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\RentalAgreement;
use App\Models\Vehicle;
use App\Services\Rent\RentLedger;
use App\Services\Rent\RentOwnershipTransfer;
use App\Support\BusinessContext;
use Carbon\Carbon;

/* Rent-to-own contracts and ownership transfer (SRS FR-14, BR-13–15, FR-08). */

require_once __DIR__.'/fleet_helpers.php';

function rtoDate(int $offsetDays): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->addDays($offsetDays)->toDateString();
}

/** Assigns a new driver to a new vehicle $ago days ago with a daily rent-to-own agreement (through the API). */
function rtoAgreement(Business $b, string $plate, int $ago, float $total, float $daily = 10000, float $deposit = 0): RentalAgreement
{
    $v = fltVehicle($b, fltType($b), $plate);
    $d = BusinessContext::run($b, fn () => Driver::create(['full_name' => 'Driver '.$plate, 'phone' => '2557'.str_pad((string) (crc32($plate) % 100000000), 8, '0', STR_PAD_LEFT)]));
    fltActAs($b);
    test()->postJson('/api/v1/assignments', [
        'vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => rtoDate(-$ago),
        'rent' => ['frequency' => 'daily', 'amount' => $daily, 'kind' => 'rent_to_own', 'contract_total' => $total, 'purchase_deposit' => $deposit, 'cash_value' => $total / 2],
    ])->assertCreated();

    return BusinessContext::run($b, fn () => RentalAgreement::where('vehicle_id', $v->id)->firstOrFail());
}

function rtoTotals(Business $b, RentalAgreement $a): array
{
    return BusinessContext::run($b, fn () => RentLedger::for(RentalAgreement::find($a->id))['totals']);
}

function rtoPay(RentalAgreement $a, float $amount, int $daysAgo = 0): void
{
    test()->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $a->id, 'amount' => $amount, 'paid_on' => rtoDate(-$daysAgo), 'payment_method' => 'cash'])->assertCreated();
}

it('matches the SRS example: 30 scheduled days, 250,000 paid → arrears 50,000, remaining 2,150,000', function () {
    $b = fltBusiness();
    $a = rtoAgreement($b, 'RTO1', 30, 2400000);
    rtoPay($a, 250000);

    $t = rtoTotals($b, $a);
    expect($t['arrears'])->toEqual(50000)
        ->and($t['remaining'])->toEqual(2150000)
        ->and($t['contract_total'])->toEqual(2400000)
        ->and($t['paid_off'])->toBeFalse();
});

it('stops instalments at the total minus the purchase deposit and reports overpayment', function () {
    $b = fltBusiness();
    $a = rtoAgreement($b, 'RTO2', 9, 50000, deposit: 10000);

    $ledger = BusinessContext::run($b, fn () => RentLedger::for(RentalAgreement::find($a->id)));
    expect($ledger['periods'])->toHaveCount(4)
        ->and(array_sum(array_column($ledger['periods'], 'due')))->toEqual(40000)
        ->and($ledger['totals']['arrears'])->toEqual(40000)
        ->and($ledger['totals']['remaining'])->toEqual(40000)
        ->and($ledger['totals']['expected_payoff_on'])->toBe(rtoDate(-6));

    rtoPay($a, 40000);
    $t = rtoTotals($b, $a);
    expect($t['arrears'])->toEqual(0)->and($t['remaining'])->toEqual(0)->and($t['paid_off'])->toBeTrue()->and($t['expected_payoff_on'])->toBeNull();

    rtoPay($a, 5000);
    expect(rtoTotals($b, $a)['overpaid'])->toEqual(5000);
});

it('extends the schedule over paused days without raising the total', function () {
    $b = fltBusiness();
    $a = rtoAgreement($b, 'RTO3', 5, 30000);
    $this->postJson("/api/v1/rental-agreements/{$a->id}/suspensions", ['reason' => 'illness', 'starts_on' => rtoDate(-4), 'ends_on' => rtoDate(-3)])->assertCreated();

    $periods = BusinessContext::run($b, fn () => RentLedger::for(RentalAgreement::find($a->id))['periods']);
    expect(array_sum(array_column($periods, 'due')))->toEqual(30000)
        ->and(end($periods)['end'])->toBe(rtoDate(-1));   // without the pause it would end on day -3
});

it('projects the payoff date at the current instalment', function () {
    $b = fltBusiness();
    $a = rtoAgreement($b, 'RTO4', 2, 100000);   // days -2, -1, 0 scheduled = 30,000; 70,000 left = 7 more days
    expect(rtoTotals($b, $a)['expected_payoff_on'])->toBe(rtoDate(7));

    $this->getJson("/api/v1/rental-agreements/{$a->id}")->assertOk()
        ->assertJsonPath('data.kind', 'rent_to_own')
        ->assertJsonPath('data.contract.total', 100000)
        ->assertJsonPath('data.contract.remaining', 100000)
        ->assertJsonPath('data.contract.expected_payoff_on', rtoDate(7));
});

it('validates the contract amounts', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'RTO5');
    $d = BusinessContext::run($b, fn () => Driver::create(['full_name' => 'D5', 'phone' => '255712345005']));
    fltActAs($b);
    $body = fn (array $rent) => ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => rtoDate(0), 'rent' => ['frequency' => 'daily', 'amount' => 10000] + $rent];

    $this->postJson('/api/v1/assignments', $body(['kind' => 'rent_to_own']))->assertStatus(422)->assertJsonValidationErrors('rent.contract_total');
    $this->postJson('/api/v1/assignments', $body(['kind' => 'rent_to_own', 'contract_total' => 100, 'purchase_deposit' => 100]))
        ->assertStatus(422)->assertJsonValidationErrors('rent.purchase_deposit');
    // A plain rent ignores contract fields.
    $this->postJson('/api/v1/assignments', $body(['kind' => 'rent', 'contract_total' => 5000]))->assertCreated();
    expect(BusinessContext::run($b, fn () => RentalAgreement::where('vehicle_id', $v->id)->value('contract_total')))->toBeNull();
});

it('corrects contract amounts with an audit row, only on rent-to-own', function () {
    $b = fltBusiness();
    $a = rtoAgreement($b, 'RTO6', 3, 200000, deposit: 20000);

    $this->postJson("/api/v1/rental-agreements/{$a->id}/corrections", ['reason' => 'Typo', 'purchase_deposit' => 250000])
        ->assertStatus(422)->assertJsonPath('errors.purchase_deposit.0', 'The purchase deposit must be less than the contract total.');
    $this->postJson("/api/v1/rental-agreements/{$a->id}/corrections", ['reason' => 'Signed price', 'contract_total' => 180000])->assertOk();
    $this->getJson("/api/v1/rental-agreements/{$a->id}")
        ->assertJsonPath('data.contract.total', 180000)
        ->assertJsonPath('data.corrections.0.field', 'contract_total')
        ->assertJsonPath('data.corrections.0.old_value', '200000.00');

    $rent = BusinessContext::run($b, fn () => RentalAgreement::create([
        'vehicle_assignment_id' => \App\Models\VehicleAssignment::create(['vehicle_id' => fltVehicle($b, fltType($b), 'RTO6B')->id, 'driver_id' => Driver::create(['full_name' => 'R', 'phone' => '255712345066'])->id, 'starts_on' => rtoDate(-1)])->id,
        'vehicle_id' => Vehicle::where('plate_number', 'RTO6B')->value('id'), 'driver_id' => Driver::where('phone', '255712345066')->value('id'),
        'starts_on' => rtoDate(-1), 'status' => 'active', 'deposit_amount' => 0, 'kind' => 'rent',
    ]));
    $this->postJson("/api/v1/rental-agreements/{$rent->id}/corrections", ['reason' => 'x', 'contract_total' => 5000])
        ->assertStatus(422)->assertJsonPath('errors.contract_total.0', 'Only a rent-to-own agreement has contract amounts.');
});

it('transfers ownership once fully paid and retires the vehicle', function () {
    $b = fltBusiness();
    $a = rtoAgreement($b, 'RTO7', 4, 30000);
    $url = "/api/v1/rental-agreements/{$a->id}/transfer";
    $body = ['transferred_on' => rtoDate(0), 'reference' => 'Sale agreement 7/2026', 'notes' => 'Card handed over'];

    $this->postJson($url, $body)->assertStatus(422)->assertJsonPath('errors.agreement.0', RentOwnershipTransfer::NOT_PAID);
    rtoPay($a, 30000);

    fltActAs($b, ['rent.view', 'rent.manage']);
    $this->postJson($url, $body)->assertForbidden();

    fltActAs($b);
    $this->postJson($url, ['transferred_on' => rtoDate(0)])->assertStatus(422)->assertJsonValidationErrors('reference');
    $this->postJson($url, $body)->assertOk()->assertJsonPath('data.status', 'completed');

    BusinessContext::run($b, function () use ($a) {
        $fresh = RentalAgreement::find($a->id);
        expect($fresh->transfer_reference)->toBe('Sale agreement 7/2026')
            ->and($fresh->ends_on->toDateString())->toBe(rtoDate(0))
            ->and(Vehicle::find($a->vehicle_id)->status)->toBe('transferred')
            ->and(\App\Models\VehicleAssignment::find($a->vehicle_assignment_id)->ends_on->toDateString())->toBe(rtoDate(0));
    });
    $this->getJson("/api/v1/rental-agreements/{$a->id}")->assertJsonPath('data.transfer.reference', 'Sale agreement 7/2026');

    // Retired: no status change, not counted against the plan, no new assignment, no correction.
    $this->postJson("/api/v1/vehicles/{$a->vehicle_id}/status", ['status' => 'available'])->assertStatus(422);
    $this->getJson('/api/v1/vehicles/summary')->assertJsonPath('data.limit.used', 0)->assertJsonPath('data.by_status.transferred', 1);
    $d2 = BusinessContext::run($b, fn () => Driver::create(['full_name' => 'Next', 'phone' => '255712345077']));
    $this->postJson('/api/v1/assignments', ['vehicle_id' => $a->vehicle_id, 'driver_id' => $d2->id, 'starts_on' => rtoDate(0), 'rent' => ['frequency' => 'daily', 'amount' => 1000]])->assertStatus(422);
    $this->postJson("/api/v1/rental-agreements/{$a->id}/corrections", ['reason' => 'x', 'contract_total' => 1])->assertStatus(422);
    $this->postJson($url, ['notes' => 'again'] + $body)->assertStatus(422)->assertJsonPath('errors.agreement.0', 'This agreement has ended.');
});

it('shows remaining-to-own on the dashboard, in the report and in the driver portal', function () {
    $b = fltBusiness();
    $a = rtoAgreement($b, 'RTO8', 2, 100000);
    rtoPay($a, 15000);

    $this->getJson('/api/v1/vehicle-dashboard')->assertOk()->assertJsonPath('data.money.remaining_to_own', 85000);
    $this->getJson('/api/v1/vehicle-reports/rent-to-own')->assertOk()
        ->assertJsonPath('data.rows.0.vehicle', 'RTO8')
        ->assertJsonPath('data.rows.0.remaining', 85000)
        ->assertJsonPath('data.totals.paid', 15000);

    $pin = $this->postJson("/api/v1/drivers/{$a->driver_id}/portal-pin")->json('data.pin');
    $phone = BusinessContext::run($b, fn () => Driver::find($a->driver_id)->phone);
    app('auth')->forgetGuards();
    $token = $this->withHeaders(['Authorization' => ''])->postJson('/api/v1/driver-portal/login', ['business' => $b->slug, 'phone' => $phone, 'pin' => $pin])->json('data.token');
    $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson('/api/v1/driver-portal/overview')->assertOk()
        ->assertJsonPath('data.0.kind', 'rent_to_own')
        ->assertJsonPath('data.0.contract.remaining', 85000);
});

it('projects the payoff date in months for monthly rent-to-own', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'RTOM1');
    $d = BusinessContext::run($b, fn () => Driver::create(['full_name' => 'Driver RTOM1', 'phone' => '255799000301']));
    fltActAs($b);
    $dueDay = min((int) substr(rtoDate(-1), 8, 2), 28);
    $this->postJson('/api/v1/assignments', [
        'vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => rtoDate(0),
        'rent' => ['frequency' => 'monthly', 'due_day' => $dueDay, 'amount' => 300000, 'kind' => 'rent_to_own', 'contract_total' => 1000000],
    ])->assertCreated();
    $a = BusinessContext::run($b, fn () => RentalAgreement::where('vehicle_id', $v->id)->firstOrFail());

    $ledger = BusinessContext::run($b, fn () => RentLedger::for(RentalAgreement::find($a->id)));
    $periods = $ledger['periods'];
    $scheduled = array_sum(array_column($periods, 'due'));
    $months = (int) ceil((1000000 - $scheduled) / 300000);
    $lastEnd = $periods[count($periods) - 1]['end'];

    expect($periods)->toHaveCount(1)
        ->and((int) substr($lastEnd, 8, 2))->toBe($dueDay)
        ->and($ledger['totals']['expected_payoff_on'])->toBe(\App\Services\Rent\RentSchedule::addMonths($lastEnd, $months, $dueDay));
});
