<?php

use App\Models\Business;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Permissions;
use App\Support\Subscription\Entitlements;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/* Stationery Phase 2, P2-4: customer orders, payments and debt (spec 2026-12-18-stationery-phase2-design.md). */

require_once __DIR__.'/stationery_helpers.php';

/**
 * A stationery shop with the Customers module, 100 pens (cost 300, retail 500), a binding service
 * (1,500, uses 1 spiral at 200), a customer and a seller.
 *
 * @return array{0: Business, 1: User, 2: int, 3: int, 4: int, 5: int, 6: int, 7: User}
 */
function orSetup(): array
{
    [$b, $admin, $shop] = svBusiness();
    DB::table('businesses')->where('id', $b->id)->update(['modules' => json_encode(['customers'])]);
    Entitlements::forget($b->fresh());
    stHeaders($admin);
    $pen = svStocked($admin, $shop, 'Pen', 100, 300, 500);
    $spiral = svStocked($admin, $shop, 'Spiral', 50, 200);
    $binding = test()->postJson('/api/v1/services', ['name' => 'Binding', 'activity' => 'binding', 'charge_unit' => 'document', 'price' => 1500,
        'materials' => [['product_id' => $spiral, 'quantity' => 1]]])->assertCreated()->json('data.id');
    $client = test()->postJson('/api/v1/clients', ['name' => 'Mwanza Secondary', 'phone' => '0754111222', 'location_id' => $shop])->assertCreated()->json('data.id');
    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);

    return [$b, $admin, $shop, $pen, $spiral, $binding, $client, $seller];
}

function orNew(int $client, int $pen, int $binding, array $over = []): TestResponse
{
    return test()->postJson('/api/v1/orders', array_merge([
        'client_id' => $client, 'due_date' => today()->addDays(3)->toDateString(), 'notes' => 'School reports',
        'items' => [['product_id' => $pen, 'quantity' => 10]],
        'services' => [['service_id' => $binding, 'quantity' => 20]],
    ], $over));
}

function orMoneyIn(int $shop): float
{
    $today = today()->toDateString();

    return (float) collect(test()->getJson("/api/v1/reports/sales?from={$today}&to={$today}&location_id={$shop}")->assertOk()->json('data'))
        ->sum(fn ($r) => (float) $r['total']);
}

it('takes an order from quotation to delivery: stock leaves on completion, money in is the payments', function () {
    [$b, $admin, $shop, $pen, $spiral, $binding, $client, $seller] = orSetup();
    stHeaders($seller);

    // 10 pens × 500 + 20 bindings × 1,500 = 35,000. A quotation reserves nothing.
    $id = orNew($client, $pen, $binding)->assertCreated()
        ->assertJsonPath('data.status', 'quotation')->assertJsonPath('data.total', '35000.00')
        ->assertJsonPath('data.balance', '35000.00')->assertJsonPath('data.location_id', $shop)->json('data.id');
    expect(svStock($b, $pen))->toBe(100.0);
    $this->postJson("/api/v1/orders/{$id}/payments", ['amount' => 1000, 'payment_method' => 'cash'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');

    // The quotation can be changed; then confirmed with a deposit.
    $this->putJson("/api/v1/orders/{$id}", ['items' => [['product_id' => $pen, 'quantity' => 20]], 'services' => [['service_id' => $binding, 'quantity' => 20]]])
        ->assertOk()->assertJsonPath('data.total', '40000.00');
    $this->postJson("/api/v1/orders/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'confirmed');
    $this->putJson("/api/v1/orders/{$id}", ['items' => [['product_id' => $pen, 'quantity' => 1]]])->assertUnprocessable();
    $this->postJson("/api/v1/orders/{$id}/payments", ['amount' => 15000, 'payment_method' => 'cash'])
        ->assertCreated()->assertJsonPath('data.paid', '15000.00')->assertJsonPath('data.balance', '25000.00');
    $this->postJson("/api/v1/orders/{$id}/payments", ['amount' => 30000, 'payment_method' => 'cash'])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');

    $this->postJson("/api/v1/orders/{$id}/start", ['assigned_user_id' => $seller->id])->assertOk()
        ->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.assigned_user_id', $seller->id);
    expect(svStock($b, $pen))->toBe(100.0);

    // Completed: the sale takes the stock and the materials, at the quoted prices.
    $saleId = $this->postJson("/api/v1/orders/{$id}/complete")->assertOk()->assertJsonPath('data.status', 'completed')->json('data.sale_id');
    expect(svStock($b, $pen))->toBe(80.0)->and(svStock($b, $spiral))->toBe(30.0);
    $sale = BusinessContext::run($b, fn () => DB::table('sales')->where('id', $saleId)->first());
    expect((float) $sale->total_amount)->toBe(40000.0)->and((int) $sale->customer_order_id)->toBe($id)->and((int) $sale->client_id)->toBe($client);

    // Delivered with a balance: debt.
    $this->postJson("/api/v1/orders/{$id}/deliver")->assertOk()->assertJsonPath('data.status', 'delivered')->assertJsonPath('data.balance', '25000.00');
    $this->postJson("/api/v1/orders/{$id}/payments", ['amount' => 25000, 'payment_method' => 'cash'])->assertCreated()->assertJsonPath('data.balance', '0.00');

    // Money in today is the 40,000 paid, not the 40,000 sale on top (no double count).
    stHeaders($admin);
    expect(orMoneyIn($shop))->toBe(40000.0);
    // Revenue and profit count the sale: P&L revenue includes it.
    $this->getJson('/api/v1/reports/pnl?from='.today()->toDateString().'&to='.today()->toDateString())->assertOk()
        ->assertJsonPath('data.revenue', '40000.00');
    // The order's sale cannot be reverted on its own.
    $this->postJson("/api/v1/sales/{$saleId}/revert", ['reason' => 'x'])->assertUnprocessable();
});

it('keeps the quoted price when the price changes before completion', function () {
    [$b, , , $pen, , $binding, $client] = orSetup();
    $id = orNew($client, $pen, $binding)->json('data.id');
    $this->putJson("/api/v1/services/{$binding}", ['price' => 2000])->assertOk();
    $this->postJson("/api/v1/orders/{$id}/confirm")->assertOk();
    $saleId = $this->postJson("/api/v1/orders/{$id}/complete")->assertOk()->json('data.sale_id');
    expect((float) BusinessContext::run($b, fn () => DB::table('sales')->where('id', $saleId)->value('total_amount')))->toBe(35000.0);
});

it('cancels before completion with a partial refund, and voids a wrong payment', function () {
    [$b, $admin, $shop, $pen, , $binding, $client, $seller] = orSetup();
    $id = orNew($client, $pen, $binding)->json('data.id');
    $this->postJson("/api/v1/orders/{$id}/confirm")->assertOk();
    $this->postJson("/api/v1/orders/{$id}/payments", ['amount' => 10000, 'payment_method' => 'cash'])->assertCreated();
    $wrong = $this->postJson("/api/v1/orders/{$id}/payments", ['amount' => 5000, 'payment_method' => 'cash'])->json('data.payments.1.id');

    // Only the owner voids, with a reason; the payment stays on record.
    stHeaders($seller);
    $this->postJson("/api/v1/orders/{$id}/payments/{$wrong}/void", ['reason' => 'Typed twice'])->assertForbidden()->assertJsonPath('permission', 'orders.cancel');
    $this->postJson("/api/v1/orders/{$id}/cancel", ['reason' => 'x'])->assertForbidden();
    stHeaders($admin);
    $this->postJson("/api/v1/orders/{$id}/payments/{$wrong}/void", ['reason' => 'Typed twice'])->assertOk()
        ->assertJsonPath('data.paid', '10000.00')->assertJsonPath('data.payments.1.voided', true);

    $this->postJson("/api/v1/orders/{$id}/cancel", ['reason' => 'Customer changed mind', 'refund_amount' => 12000, 'refund_method' => 'cash'])
        ->assertUnprocessable()->assertJsonValidationErrors('refund_amount');
    $this->postJson("/api/v1/orders/{$id}/cancel", ['reason' => 'Customer changed mind', 'refund_amount' => 6000, 'refund_method' => 'cash'])
        ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.paid', '4000.00');
    expect(svStock($b, $pen))->toBe(100.0)->and(orMoneyIn($shop))->toBe(4000.0);   // 10,000 in, 6,000 back; the kept part stays
    $this->postJson("/api/v1/orders/{$id}/complete")->assertUnprocessable();
    $this->postJson("/api/v1/orders/{$id}/payments", ['amount' => 1, 'payment_method' => 'cash'])->assertUnprocessable();
});

it('reports debt by customer with overdue amounts, and shows orders on the dashboard', function () {
    [, $admin, $shop, $pen, , $binding, $client] = orSetup();
    stHeaders($admin);
    $late = orNew($client, $pen, $binding, ['due_date' => today()->subDay()->toDateString()])->json('data.id');
    $this->postJson("/api/v1/orders/{$late}/confirm")->assertOk();
    $this->postJson("/api/v1/orders/{$late}/payments", ['amount' => 5000, 'payment_method' => 'cash'])->assertCreated();
    $this->postJson("/api/v1/orders/{$late}/complete")->assertOk()->assertJsonPath('data.overdue', true);
    $open = orNew($client, $pen, $binding, ['due_date' => today()->toDateString()])->json('data.id');
    $this->postJson("/api/v1/orders/{$open}/confirm")->assertOk();

    $report = $this->getJson('/api/v1/reports/orders')->assertOk()->json('data');
    expect($report['debt_total'])->toBe('30000.00')
        ->and($report['debt'][0])->toMatchArray(['client_name' => 'Mwanza Secondary', 'orders' => 1, 'balance' => '30000.00', 'overdue' => '30000.00'])
        ->and($report['payments_total'])->toBe('5000.00');
    $this->getJson('/api/v1/orders?status=debt')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $late);

    $orders = $this->getJson("/api/v1/dashboard?location_id={$shop}")->assertOk()->json('data.stationery.orders');
    expect($orders)->toBe(['open' => 1, 'due' => 2, 'debt' => '30000.00']);
});

it('keeps a seller to their own shop and orders to the Customers module and stationery', function () {
    [$b, $admin] = stCreate(['start' => 'payment', 'payment' => ['billing_cycle' => 'monthly', 'amount' => 40000, 'payment_method' => 'cash', 'paid_at' => now()->toDateString()]]);
    DB::table('businesses')->where('id', $b->id)->update(['modules' => json_encode(['customers', 'distribution'])]);
    Entitlements::forget($b->fresh());
    $shops = BusinessContext::run($b, fn () => DB::table('locations')->where('type', 'shop')->orderBy('id')->pluck('id')->all());
    stHeaders($admin);
    $pen = svStocked($admin, $shops[0], 'Pen', 10, 300, 500);
    $client = $this->postJson('/api/v1/clients', ['name' => 'Asha', 'location_id' => $shops[0]])->json('data.id');
    $id = $this->postJson('/api/v1/orders', ['client_id' => $client, 'location_id' => $shops[0], 'items' => [['product_id' => $pen, 'quantity' => 1]]])
        ->assertCreated()->json('data.id');

    // A customer of another shop cannot be put on an order (it would show that shop's client).
    $otherClient = $this->postJson('/api/v1/clients', ['name' => 'Juma', 'location_id' => $shops[1]])->json('data.id');
    $this->postJson('/api/v1/orders', ['client_id' => $otherClient, 'location_id' => $shops[0], 'items' => [['product_id' => $pen, 'quantity' => 1]]])
        ->assertUnprocessable()->assertJsonValidationErrors('client_id');
    $this->putJson("/api/v1/orders/{$id}", ['client_id' => $otherClient])->assertUnprocessable()->assertJsonValidationErrors('client_id');

    $elsewhere = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shops[1]]);
    stHeaders($elsewhere);
    $this->getJson('/api/v1/orders')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/orders/{$id}")->assertNotFound();
    $this->postJson("/api/v1/orders/{$id}/confirm")->assertNotFound();
    expect(Permissions::for($elsewhere))->toContain('orders.manage')->not->toContain('orders.cancel');

    // Without the Customers module there are no orders.
    DB::table('businesses')->where('id', $b->id)->update(['modules' => json_encode(['distribution'])]);
    Entitlements::forget($b->fresh());
    stHeaders($admin);
    $this->getJson('/api/v1/orders')->assertForbidden()->assertJsonPath('code', 'module_disabled');
    $this->getJson('/api/v1/orders', stHeaders(User::factory()->admin()->create(['business_id' => 1])))->assertForbidden();
    expect(Permissions::for(User::factory()->seller()->create(['business_id' => 1])))->not->toContain('orders.manage');
});

it('needs at least one line, and refuses a service that is off', function () {
    [, , , $pen, , $binding, $client] = orSetup();
    $this->postJson('/api/v1/orders', ['client_id' => $client])->assertUnprocessable()->assertJsonValidationErrors('items');
    $this->putJson('/api/v1/services/activities', ['off' => ['binding']])->assertOk();
    orNew($client, $pen, $binding)->assertUnprocessable()->assertJsonValidationErrors('services.0.service_id');
});
