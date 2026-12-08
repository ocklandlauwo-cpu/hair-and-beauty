<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * Project 5, Task 6: distributions, stock adjust, forecasts and fastest products with decimal quantities.
 */

/** A kg product with 10 kg in the store, an empty shop, an admin and a seller in that shop. */
function msfFixtures(): array
{
    DB::table('businesses')->where('id', 1)->update([
        'is_active' => true,
        'plan_id' => Plan::where('code', 'professional')->value('id'),
        'modules' => json_encode(Business::MODULES),
        'trial_ends_at' => now()->addDays(30)->toDateString(),
    ]);

    $now = now();
    $store = DB::table('locations')->insertGetId(['name' => 'MStore'.uniqid(), 'type' => 'store', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $shop = DB::table('locations')->insertGetId(['name' => 'MShop'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $cat = DB::table('categories')->insertGetId(['name' => 'MCat'.uniqid(), 'created_at' => $now, 'updated_at' => $now]);
    $product = DB::table('products')->insertGetId([
        'category_id' => $cat, 'name' => 'MProd '.uniqid(), 'measure' => 'kg',
        'wholesale_price' => 8000, 'retail_price' => 12000, 'created_at' => $now, 'updated_at' => $now,
    ]);

    app('auth')->forgetGuards();
    $admin = User::factory()->admin()->create();
    $seller = User::factory()->seller()->create(['location_id' => $shop]);

    DB::table('stock_movements')->insert([
        'product_id' => $product, 'location_id' => $store, 'movement_type' => 'purchase', 'quantity' => '10',
        'reference_type' => 'test', 'reference_id' => 1, 'unit_cost' => 500, 'performed_by' => $admin->id, 'created_at' => $now,
    ]);
    Sanctum::actingAs($admin);

    return compact('store', 'shop', 'cat', 'product', 'admin', 'seller');
}

function msfStock(int $product, int $location): string
{
    return (string) DB::table('v_current_stock')->where('product_id', $product)->where('location_id', $location)->value('current_stock');
}

function msfDistribute($test, array $f, string $qty)
{
    return $test->postJson('/api/v1/distributions', [
        'from_location_id' => $f['store'], 'to_location_id' => $f['shop'], 'distributed_at' => now()->toIso8601String(),
        'items' => [['product_id' => $f['product'], 'quantity_sent' => $qty]],
    ]);
}

/** Confirms as the destination shop's seller (the only role the policy lets receive), then acts as the admin again. */
function msfConfirm($test, array $f, int $distribution, string $received)
{
    $item = DB::table('distribution_items')->where('distribution_id', $distribution)->value('id');
    Sanctum::actingAs($f['seller']);
    DB::statement("SELECT set_config('app.role', 'seller', false)");
    DB::statement("SELECT set_config('app.location_ids', '".json_encode([$f['shop']])."', false)");
    try {
        return $test->postJson("/api/v1/distributions/{$distribution}/confirm", [
            'items' => [['distribution_item_id' => $item, 'quantity_received' => $received]],
        ]);
    } finally {
        DB::statement("SELECT set_config('app.role', 'admin', false)");
        DB::unprepared('RESET app.location_ids');
        Sanctum::actingAs($f['admin']);
    }
}

it('sends 2.75 kg from the store to a shop and stores the decimal', function () {
    $f = msfFixtures();

    $id = msfDistribute($this, $f, '2.75')->assertCreated()->json('data.id');

    expect(msfStock($f['product'], $f['store']))->toBe('7.250')
        ->and(DB::table('distribution_items')->where('distribution_id', $id)->value('quantity_sent'))->toBe('2.750');
    $this->getJson("/api/v1/distributions/{$id}")->assertOk()->assertJsonPath('data.items.0.quantity_sent', '2.750')
        ->assertJsonPath('data.items.0.measure', 'kg');
});

it('refuses 8 kg when the store holds 7.25 and says so', function () {
    $f = msfFixtures();
    msfDistribute($this, $f, '2.75')->assertCreated();

    $response = msfDistribute($this, $f, '8')->assertStatus(422);

    expect($response->json('message'))->toContain('have 7.25')->not->toContain('7.250');
});

it('keeps whole-number stock messages unchanged', function () {
    $f = msfFixtures();

    $response = msfDistribute($this, $f, '11')->assertStatus(422);

    expect($response->json('message'))->toBe("Insufficient stock for product #{$f['product']}: have 10, requested 11.");
});

it('confirms a distribution with a received quantity short by 0.25 as a discrepancy', function () {
    $f = msfFixtures();
    $id = msfDistribute($this, $f, '2.75')->assertCreated()->json('data.id');
    msfConfirm($this, $f, $id, '2.5')->assertOk()->assertJsonPath('data.status', 'discrepancy');

    expect(msfStock($f['product'], $f['shop']))->toBe('2.500')
        ->and(DB::table('distribution_items')->where('distribution_id', $id)->value('quantity_received'))->toBe('2.500');
});

it('confirms a decimal distribution received in full as confirmed', function () {
    $f = msfFixtures();
    $id = msfDistribute($this, $f, '2.75')->assertCreated()->json('data.id');
    msfConfirm($this, $f, $id, '2.750')->assertOk()->assertJsonPath('data.status', 'confirmed');

    expect(msfStock($f['product'], $f['shop']))->toBe('2.750');
});

it('reverts and cancels decimal distributions exactly', function () {
    $f = msfFixtures();
    $id = msfDistribute($this, $f, '2.75')->assertCreated()->json('data.id');
    msfConfirm($this, $f, $id, '2.5')->assertOk();

    $this->postJson("/api/v1/distributions/{$id}/revert")->assertOk();
    expect(msfStock($f['product'], $f['shop']))->toBe('0.000');

    $this->postJson("/api/v1/distributions/{$id}/cancel")->assertOk();
    expect(msfStock($f['product'], $f['store']))->toBe('10.000');
});

it('adjusts a shop to 1.125 kg', function () {
    $f = msfFixtures();

    $this->postJson('/api/v1/stock/adjust', ['product_id' => $f['product'], 'location_id' => $f['shop'], 'new_quantity' => '1.125'])
        ->assertOk()->assertJsonPath('message', 'Stock adjusted');

    expect(msfStock($f['product'], $f['shop']))->toBe('1.125')
        ->and(DB::table('stock_movements')->where('movement_type', 'adjustment')->where('product_id', $f['product'])->orderBy('id')->value('quantity'))->toBe('1.125');

    // Down by a fraction, and a no-change request.
    $this->postJson('/api/v1/stock/adjust', ['product_id' => $f['product'], 'location_id' => $f['shop'], 'new_quantity' => '0.5'])->assertOk();
    expect(msfStock($f['product'], $f['shop']))->toBe('0.500');
    $this->postJson('/api/v1/stock/adjust', ['product_id' => $f['product'], 'location_id' => $f['shop'], 'new_quantity' => '0.500', 'notes' => 'recount'])
        ->assertOk()->assertJsonPath('message', 'No change — quantity is already 0.5');
});

function msfSell(int $shop, int $product, string $qty, int $sellerId, $date = null): void
{
    $saleId = DB::table('sales')->insertGetId([
        'location_id' => $shop, 'sold_by' => $sellerId, 'payment_method' => 'cash', 'total_amount' => 1000,
        'discount_amount' => 0, 'sale_date' => $date ?? today(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('sale_items')->insert([
        'sale_id' => $saleId, 'product_id' => $product, 'quantity' => $qty,
        'unit_price' => 1500, 'unit_cost' => 1000, 'price_tier' => 'retail', 'created_at' => now(),
    ]);
}

it('rounds a purchase forecast up to a whole number', function () {
    $f = msfFixtures();
    // 12.3 kg over 90 days = 0.1367/day; x 30 x 2 months = 8.2 -> 9
    msfSell($f['shop'], $f['product'], '12.3', $f['seller']->id);
    DB::table('stock_movements')->insert([
        'product_id' => $f['product'], 'location_id' => $f['shop'], 'movement_type' => 'distribution_in', 'quantity' => '2.5',
        'reference_type' => 'test', 'reference_id' => 2, 'unit_cost' => 500, 'performed_by' => $f['admin']->id, 'created_at' => now(),
    ]);

    $row = collect($this->getJson("/api/v1/purchases/forecast?location_id={$f['shop']}&months=2")->assertOk()->json('data'))
        ->firstWhere('product_id', $f['product']);

    expect((int) $row['projected_need'])->toBe(9)
        ->and((float) $row['current_stock'])->toBe(2.5)
        ->and((int) $row['suggested_purchase_qty'])->toBe(7) // CEIL(projected 9 - stock 2.5)
        ->and($row['measure'])->toBe('kg');
});

it('suggests a whole-number movement for a measured product', function () {
    $f = msfFixtures();
    $now = now();
    $deficit = DB::table('locations')->insertGetId(['name' => 'MDef'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    // Source shop: 30.5 kg, no sales. Deficit shop: 9 kg sold in 90 days (0.1/day -> target 3 kg), 0.7 kg on hand (shortfall 2.3: CEIL gives 3, ROUND would give 2).
    foreach ([[$f['shop'], '30.5'], [$deficit, '0.7']] as [$loc, $qty]) {
        DB::table('stock_movements')->insert([
            'product_id' => $f['product'], 'location_id' => $loc, 'movement_type' => 'distribution_in', 'quantity' => $qty,
            'reference_type' => 'test', 'reference_id' => 3, 'unit_cost' => 500, 'performed_by' => $f['admin']->id, 'created_at' => $now,
        ]);
    }
    msfSell($deficit, $f['product'], '9', $f['seller']->id);

    $row = collect($this->getJson('/api/v1/distributions/suggested-movements')->assertOk()->json('data'))
        ->firstWhere('product_id', $f['product']);

    expect($row['to_location_id'])->toBe($deficit)
        ->and($row['suggested_qty'])->toBe(3) // shortfall 3 - 0.7 = 2.3 -> 3 (round() would give 2)
        ->and($row['measure'])->toBe('kg');
});

it('reports units sold of a measured product as a decimal', function () {
    $f = msfFixtures();
    msfSell($f['shop'], $f['product'], '0.5', $f['seller']->id);
    msfSell($f['shop'], $f['product'], '0.375', $f['seller']->id);

    $row = collect($this->getJson('/api/v1/ai-reports/fastest-products')->assertOk()->json('data'))
        ->firstWhere('product_id', $f['product']);

    expect($row['units_sold'])->toBe('0.875')
        ->and($row['measure'])->toBe('kg');
});

it('carries the product measure on low and slow stock alerts and the movement history', function () {
    $f = msfFixtures();
    // Sold 61 days ago in the shop, which holds nothing: a low-stock alert (inside the 90-day window)
    // and slow stock (no sale for 60 days) for the store's 10 kg.
    msfSell($f['shop'], $f['product'], '3', $f['seller']->id, today()->subDays(61));

    $low = collect($this->getJson('/api/v1/stock/alerts/low')->assertOk()->json('data'))
        ->first(fn ($r) => $r['product_id'] === $f['product'] && $r['location_id'] === $f['shop']);
    $slow = collect($this->getJson('/api/v1/stock/alerts/slow')->assertOk()->json('data'))->firstWhere('product_id', $f['product']);

    expect($low['measure'])->toBe('kg')
        ->and($slow['measure'])->toBe('kg')
        ->and($slow['total_stock'])->toBe('10.000');
    $this->getJson("/api/v1/stock/movements/history?product_id={$f['product']}&location_id={$f['store']}")
        ->assertOk()->assertJsonPath('meta.measure', 'kg');
});
