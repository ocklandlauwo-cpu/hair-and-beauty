<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function bankFixtures(): array
{
    $shopId = DB::table('locations')->insertGetId(['name' => 'BShop'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $admin  = User::factory()->admin()->create();
    $seller = User::factory()->seller()->create(['location_id' => $shopId]);
    $day    = today()->subDay()->toDateString();

    $sale = fn (string $method, float $amount, bool $reverted = false) => DB::table('sales')->insert([
        'location_id' => $shopId, 'sold_by' => $seller->id, 'payment_method' => $method,
        'total_amount' => $amount, 'discount_amount' => 0, 'is_reverted' => $reverted,
        'sale_date' => $day, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $sale('cash', 10000);
    $sale('cash', 5000);
    $sale('nmb', 7000);
    $sale('airtel', 3000);
    $sale('cash', 99999, true);

    return compact('shopId', 'admin', 'seller', 'day');
}

it('sales report splits a shop day by payment method and excludes reverted sales', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['admin']);

    $this->getJson("/api/v1/reports/sales?from={$f['day']}&to={$f['day']}&location_id={$f['shopId']}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.cash', '15000.00')
        ->assertJsonPath('data.0.nmb', '7000.00')
        ->assertJsonPath('data.0.mobile', '3000.00')
        ->assertJsonPath('data.0.methods', ['nmb' => '7000.00', 'airtel' => '3000.00', 'vodacom' => '0.00', 'tigo' => '0.00', 'cash' => '15000.00'])
        ->assertJsonPath('data.0.by_type', ['mobile_money' => '3000.00', 'bank' => '7000.00', 'cash' => '15000.00', 'other' => '0.00'])
        ->assertJsonPath('data.0.total', '25000.00')
        ->assertJsonPath('data.0.saloon', '0.00')
        ->assertJsonPath('data.0.deposits', ['nmb' => null, 'cash' => null, 'mobile' => null, 'saloon' => null]);
});

it('verifying a deposit snapshots the cash total, shows on the report, and counts as money in', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['admin']);
    $before = (float) $this->getJson('/api/v1/bank/summary')->json('data.money_in');

    $this->postJson('/api/v1/bank-deposits', [
        'location_id' => $f['shopId'], 'deposit_date' => $f['day'], 'channel' => 'cash', 'slip_reference' => 'SLIP-123',
    ])->assertCreated()->assertJsonPath('data.amount', '15000.00');

    $this->getJson("/api/v1/reports/sales?from={$f['day']}&to={$f['day']}&location_id={$f['shopId']}")
        ->assertJsonPath('data.0.deposits.cash.amount', '15000.00')
        ->assertJsonPath('data.0.deposits.cash.slip_reference', 'SLIP-123');

    expect((float) $this->getJson('/api/v1/bank/summary')->json('data.money_in'))->toBe($before + 15000);
});

it('rejects verifying the same day twice', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['admin']);
    $payload = ['location_id' => $f['shopId'], 'deposit_date' => $f['day'], 'channel' => 'cash'];

    $this->postJson('/api/v1/bank-deposits', $payload)->assertCreated();
    $this->travel(11)->seconds(); // step past the duplicate-submission window
    $this->postJson('/api/v1/bank-deposits', $payload)->assertStatus(422);
});

it('unverifying a deposit removes it from money in', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['admin']);
    $before = (float) $this->getJson('/api/v1/bank/summary')->json('data.money_in');

    $id = $this->postJson('/api/v1/bank-deposits', ['location_id' => $f['shopId'], 'deposit_date' => $f['day'], 'channel' => 'cash'])->json('data.id');
    $this->deleteJson("/api/v1/bank-deposits/{$id}")->assertNoContent();

    expect((float) $this->getJson('/api/v1/bank/summary')->json('data.money_in'))->toBe($before);
});

it('withdrawals count as money out and reduce the current amount', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['admin']);
    $before = $this->getJson('/api/v1/bank/summary')->json('data');

    $this->postJson('/api/v1/bank-withdrawals', [
        'amount' => 4000, 'withdrawal_date' => today()->toDateString(), 'reason' => 'Supplier payment',
    ])->assertCreated();

    $after = $this->getJson('/api/v1/bank/summary')->assertOk()->json('data');
    expect((float) $after['money_out'])->toBe((float) $before['money_out'] + 4000);
    expect((float) $after['current_amount'])->toBe((float) $before['current_amount'] - 4000);
    expect($after['recent_withdrawals'][0]['reason'])->toBe('Supplier payment');
});

it('non-admins cannot see the sales report or touch the bank', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['seller']);

    $this->getJson("/api/v1/reports/sales?from={$f['day']}&to={$f['day']}")->assertForbidden();
    $this->getJson('/api/v1/bank/summary')->assertForbidden();
    $this->postJson('/api/v1/bank-deposits', ['location_id' => $f['shopId'], 'deposit_date' => $f['day'], 'channel' => 'cash'])->assertForbidden();
    $this->postJson('/api/v1/bank-withdrawals', ['amount' => 1, 'withdrawal_date' => $f['day'], 'reason' => 'x'])->assertForbidden();
});

it('cash, NMB and mobile money are verified separately and all add up in money in', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['admin']);
    $before = (float) $this->getJson('/api/v1/bank/summary')->json('data.money_in');

    foreach (['cash' => '15000.00', 'nmb' => '7000.00', 'mobile' => '3000.00'] as $channel => $expected) {
        $this->postJson('/api/v1/bank-deposits', ['location_id' => $f['shopId'], 'deposit_date' => $f['day'], 'channel' => $channel])
            ->assertCreated()
            ->assertJsonPath('data.amount', $expected);
    }

    $this->getJson("/api/v1/reports/sales?from={$f['day']}&to={$f['day']}&location_id={$f['shopId']}")
        ->assertJsonPath('data.0.deposits.nmb.amount', '7000.00')
        ->assertJsonPath('data.0.deposits.mobile.amount', '3000.00');

    expect((float) $this->getJson('/api/v1/bank/summary')->json('data.money_in'))->toBe($before + 25000);
});

function addSaloonSale(int $shopId, int $userId, string $day, float $amount): void
{
    DB::statement("SELECT set_config('app.role', 'admin', false)");
    $providerId = DB::table('providers')->insertGetId(['name' => 'BProv'.uniqid(), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $serviceId = DB::table('saloon_services')->insertGetId(['name' => 'BServ'.uniqid(), 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('saloon_sales')->insert([
        'location_id' => $shopId, 'provider_id' => $providerId, 'saloon_service_id' => $serviceId,
        'amount' => $amount, 'sale_date' => $day, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::unprepared('RESET app.role');
}

it('sales report includes saloon sales in their own column and in the total', function () {
    $f = bankFixtures();
    addSaloonSale($f['shopId'], $f['seller']->id, $f['day'], 4000);
    addSaloonSale($f['shopId'], $f['seller']->id, $f['day'], 6000);
    Sanctum::actingAs($f['admin']);

    $this->getJson("/api/v1/reports/sales?from={$f['day']}&to={$f['day']}&location_id={$f['shopId']}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.saloon', '10000.00')
        ->assertJsonPath('data.0.saloon_count', 2)
        ->assertJsonPath('data.0.total', '35000.00');
});

it('shows a row for a day with only saloon sales', function () {
    $f = bankFixtures();
    $otherDay = today()->subDays(2)->toDateString();
    addSaloonSale($f['shopId'], $f['seller']->id, $otherDay, 8000);
    Sanctum::actingAs($f['admin']);

    $this->getJson("/api/v1/reports/sales?from={$otherDay}&to={$otherDay}&location_id={$f['shopId']}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.sales_count', 0)
        ->assertJsonPath('data.0.cash', '0.00')
        ->assertJsonPath('data.0.saloon', '8000.00')
        ->assertJsonPath('data.0.total', '8000.00');
});

it('verifying saloon sales snapshots the saloon total and counts as money in', function () {
    $f = bankFixtures();
    addSaloonSale($f['shopId'], $f['seller']->id, $f['day'], 4500);
    Sanctum::actingAs($f['admin']);
    $before = (float) $this->getJson('/api/v1/bank/summary')->json('data.money_in');

    $this->postJson('/api/v1/bank-deposits', ['location_id' => $f['shopId'], 'deposit_date' => $f['day'], 'channel' => 'saloon'])
        ->assertCreated()->assertJsonPath('data.amount', '4500.00');

    $this->getJson("/api/v1/reports/sales?from={$f['day']}&to={$f['day']}&location_id={$f['shopId']}")
        ->assertJsonPath('data.0.deposits.saloon.amount', '4500.00')
        ->assertJsonPath('data.0.deposits.cash', null);

    expect((float) $this->getJson('/api/v1/bank/summary')->json('data.money_in'))->toBe($before + 4500);
});

it('rejects verifying saloon when the shop had no saloon sales that day', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['admin']);

    $this->postJson('/api/v1/bank-deposits', ['location_id' => $f['shopId'], 'deposit_date' => $f['day'], 'channel' => 'saloon'])
        ->assertStatus(422);
});

it('summary lists only the three latest withdrawals', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['admin']);
    foreach (range(1, 4) as $i) {
        $this->postJson('/api/v1/bank-withdrawals', [
            'amount' => 100 * $i, 'withdrawal_date' => today()->toDateString(), 'reason' => "W{$i}",
        ])->assertCreated();
    }

    $recent = $this->getJson('/api/v1/bank/summary')->assertOk()->json('data.recent_withdrawals');
    expect(array_column($recent, 'reason'))->toBe(['W4', 'W3', 'W2']);
});

it('transactions list deposits and withdrawals, newest first, filtered by date range and direction', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['admin']);
    $this->postJson('/api/v1/bank-deposits', [
        'location_id' => $f['shopId'], 'deposit_date' => $f['day'], 'channel' => 'cash', 'slip_reference' => 'S-1',
    ])->assertCreated();
    $this->postJson('/api/v1/bank-withdrawals', [
        'amount' => 4000, 'withdrawal_date' => $f['day'], 'reason' => 'Supplier payment',
    ])->assertCreated();
    $old = today()->subDays(40)->toDateString();
    $this->postJson('/api/v1/bank-withdrawals', ['amount' => 900, 'withdrawal_date' => $old, 'reason' => 'Old one'])->assertCreated();

    $all = $this->getJson("/api/v1/bank/transactions?from={$f['day']}&to={$f['day']}")->assertOk();
    $mine = collect($all->json('data'))->filter(fn ($r) => $r['direction'] === 'out' ? $r['description'] === 'Supplier payment' : $r['location_id'] === $f['shopId'])->values();
    expect($mine)->toHaveCount(2);
    $deposit = $mine->firstWhere('direction', 'in');
    expect($deposit['amount'])->toBe('15000.00')
        ->and($deposit['date'])->toBe($f['day'])
        ->and($deposit['description'])->toBe('Cash')
        ->and($deposit['slip_reference'])->toBe('S-1');
    expect(collect($all->json('data'))->pluck('description'))->not->toContain('Old one');
    expect((float) $all->json('meta.money_in'))->toBeGreaterThanOrEqual(15000.0)
        ->and((float) $all->json('meta.money_out'))->toBeGreaterThanOrEqual(4000.0);

    $out = $this->getJson("/api/v1/bank/transactions?from={$old}&to={$f['day']}&direction=out")->assertOk();
    expect(collect($out->json('data'))->pluck('direction')->unique()->all())->toBe(['out'])
        ->and(collect($out->json('data'))->pluck('description'))->toContain('Old one', 'Supplier payment')
        ->and($out->json('meta.money_in'))->toBe('0.00');
    $dates = collect($out->json('data'))->pluck('date')->all();
    $sorted = $dates;
    rsort($sorted);
    expect($dates)->toBe($sorted);

    $in = $this->getJson("/api/v1/bank/transactions?from={$f['day']}&to={$f['day']}&direction=in")->assertOk();
    expect(collect($in->json('data'))->pluck('direction')->unique()->all())->toBe(['in']);
});

it('transactions validate the range and need bank.manage', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['admin']);
    $this->getJson('/api/v1/bank/transactions?from=2026-02-10&to=2026-02-01')->assertUnprocessable();
    $this->getJson('/api/v1/bank/transactions?from=2026-02-01&to=2026-02-10&direction=sideways')->assertUnprocessable();

    Sanctum::actingAs($f['seller']);
    $this->getJson('/api/v1/bank/transactions?from=2026-02-01&to=2026-02-10')->assertForbidden();
});

it('a manual deposit counts as money in and lists as a transaction', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['admin']);
    $before = $this->getJson('/api/v1/bank/summary')->json('data');

    $this->postJson('/api/v1/bank-manual-deposits', [
        'amount' => 250000, 'deposit_date' => $f['day'], 'reason' => 'Owner capital',
    ])->assertCreated()->assertJsonPath('data.reason', 'Owner capital');

    $after = $this->getJson('/api/v1/bank/summary')->json('data');
    expect((float) $after['money_in'])->toBe((float) $before['money_in'] + 250000)
        ->and((float) $after['current_amount'])->toBe((float) $before['current_amount'] + 250000);

    $in = $this->getJson("/api/v1/bank/transactions?from={$f['day']}&to={$f['day']}&direction=in")->assertOk();
    $row = collect($in->json('data'))->firstWhere('description', 'Owner capital');
    expect($row)->not->toBeNull()
        ->and($row['direction'])->toBe('in')
        ->and($row['source'])->toBe('manual')
        ->and($row['amount'])->toBe('250000.00')
        ->and($row['location_name'])->toBeNull()
        ->and($row['by_name'])->toBe($f['admin']->name);
    expect((float) $in->json('meta.money_in'))->toBeGreaterThanOrEqual(250000.0);

    $out = $this->getJson("/api/v1/bank/transactions?from={$f['day']}&to={$f['day']}&direction=out")->assertOk();
    expect(collect($out->json('data'))->pluck('description'))->not->toContain('Owner capital');
});

it('a manual deposit is validated and needs bank.manage', function () {
    $f = bankFixtures();
    Sanctum::actingAs($f['admin']);
    $this->postJson('/api/v1/bank-manual-deposits', ['amount' => 0, 'deposit_date' => $f['day'], 'reason' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');
    $this->postJson('/api/v1/bank-manual-deposits', ['amount' => 10, 'deposit_date' => today()->addDay()->toDateString(), 'reason' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('deposit_date');
    $this->postJson('/api/v1/bank-manual-deposits', ['amount' => 10, 'deposit_date' => $f['day']])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');

    Sanctum::actingAs($f['seller']);
    $this->postJson('/api/v1/bank-manual-deposits', ['amount' => 10, 'deposit_date' => $f['day'], 'reason' => 'x'])->assertForbidden();
});
