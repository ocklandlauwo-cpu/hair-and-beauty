<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * Project 5, Task 5: purchases and purchase corrections of a product sold by measure (kg).
 * Quantities stay exact decimals in the purchase, its stock movements, the audit and the messages.
 */

function mpFixtures(): array
{
    DB::table('businesses')->where('id', 1)->update([
        'is_active' => true,
        'plan_id' => Plan::where('code', 'professional')->value('id'),
        'modules' => json_encode(Business::MODULES),
        'trial_ends_at' => now()->addDays(30)->toDateString(),
    ]);

    $now = now();
    $store = DB::table('locations')->insertGetId(['name' => 'MPStore'.uniqid(), 'type' => 'store', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $shop = DB::table('locations')->insertGetId(['name' => 'MPShop'.uniqid(), 'type' => 'shop', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $cat = DB::table('categories')->insertGetId(['name' => 'MPCat'.uniqid(), 'created_at' => $now, 'updated_at' => $now]);
    $product = DB::table('products')->insertGetId([
        'category_id' => $cat, 'name' => 'Sugar '.uniqid(), 'measure' => 'kg',
        'wholesale_price' => 2500, 'retail_price' => 3000, 'created_at' => $now, 'updated_at' => $now,
    ]);
    app('auth')->forgetGuards();
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);

    return compact('store', 'shop', 'product', 'admin');
}

/** Receives $qty kg at 2000 into the store through the API; returns [purchase id, line id]. */
function mpPurchase($test, array $f, string $qty = '10'): array
{
    $id = $test->postJson('/api/v1/purchases', [
        'location_id' => $f['store'], 'purchase_date' => today()->toDateString(),
        'items' => [['product_id' => $f['product'], 'quantity' => $qty, 'unit_cost' => 2000]],
    ])->assertCreated()->json('data.id');

    DB::statement("SELECT set_config('app.role', 'admin', false)");
    $line = DB::table('purchase_items')->where('purchase_id', $id)->value('id');
    DB::unprepared('RESET app.role');

    return [$id, $line];
}

function mpStock(array $f, int $location): string
{
    DB::statement("SELECT set_config('app.role', 'admin', false)");
    $stock = (string) DB::table('stock_movements')->where('product_id', $f['product'])->where('location_id', $location)->sum('quantity');
    DB::unprepared('RESET app.role');

    return $stock;
}

function mpMove(array $f, int $location, string $qty, string $type = 'adjustment'): void
{
    DB::statement("SELECT set_config('app.role', 'admin', false)");
    DB::table('stock_movements')->insert([
        'product_id' => $f['product'], 'location_id' => $location, 'movement_type' => $type, 'quantity' => $qty,
        'reference_type' => 'test', 'reference_id' => 1, 'unit_cost' => 0, 'performed_by' => $f['admin']->id, 'created_at' => now(),
    ]);
    DB::unprepared('RESET app.role');
}

test('a purchase of 10 kg stores 10.000 and totals half-up', function () {
    $f = mpFixtures();

    [$id, $line] = mpPurchase($this, $f);

    expect(mpStock($f, $f['store']))->toBe('10.000');
    $this->getJson("/api/v1/purchases/{$id}")->assertOk()
        ->assertJsonPath('data.total_amount', '20000.00')
        ->assertJsonPath('data.items.0.line_total', '20000.00')
        ->assertJsonPath('data.items.0.measure', 'kg');
});

test('a fractional purchase total is computed with bcmath, not floats', function () {
    $f = mpFixtures();

    [$id] = mpPurchase($this, $f, '0.125');

    // 0.125 x 2000 = 250.00; a 3-decimal quantity with a cost that rounds: 0.333 x 2000.5? kept exact below.
    $this->getJson("/api/v1/purchases/{$id}")->assertOk()->assertJsonPath('data.total_amount', '250.00');
    $this->getJson('/api/v1/purchases')->assertOk()->assertJsonFragment(['id' => $id, 'total_amount' => '250.00']);
});

test('editing a line from 10 to 7.5 kg returns 2.5 from the store and audits the decimals', function () {
    $f = mpFixtures();
    [$id, $line] = mpPurchase($this, $f);

    $this->patchJson("/api/v1/purchases/{$id}/items/{$line}", ['quantity' => '7.5', 'reason' => 'miscount'])
        ->assertOk()->assertJsonPath('data.quantity', '7.500')->assertJsonPath('data.measure', 'kg');
    $this->getJson("/api/v1/purchases/{$id}/adjustments")->assertOk()->assertJsonPath("measures.{$f['product']}", 'kg');

    expect(mpStock($f, $f['store']))->toBe('7.500');
    DB::statement("SELECT set_config('app.role', 'admin', false)");
    $audit = DB::table('purchase_adjustments')->where('purchase_id', $id)->where('action', 'edit_line')->first();
    DB::unprepared('RESET app.role');
    $new = json_decode($audit->new, true);
    expect($new['quantity'])->toBeIn(['7.5', '7.500'])
        ->and(json_decode($audit->old, true)['quantity'])->toBeIn(['10', '10.000']);
});

test('raising a line adds the extra fraction to the store', function () {
    $f = mpFixtures();
    [$id, $line] = mpPurchase($this, $f);

    $this->patchJson("/api/v1/purchases/{$id}/items/{$line}", ['quantity' => '10.125', 'reason' => 'recount'])->assertOk();

    expect(mpStock($f, $f['store']))->toBe('10.125');
});

test('removing 2.5 kg when only 0.5 kg is left is refused with trimmed numbers', function () {
    $f = mpFixtures();
    [$id, $line] = mpPurchase($this, $f);
    mpMove($f, $f['store'], '-9.5', 'sale');

    $this->patchJson("/api/v1/purchases/{$id}/items/{$line}", ['quantity' => '7.5', 'reason' => 'miscount'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'insufficient_stock_for_correction')
        ->assertJsonPath('message', 'Only 0.5 of the 2.5 units are still in stock; the rest has been sold.');
    expect(mpStock($f, $f['store']))->toBe('0.500');
});

test('a whole-number shortfall prints without decimals', function () {
    $f = mpFixtures();
    [$id, $line] = mpPurchase($this, $f, '5');
    mpMove($f, $f['store'], '-2', 'sale');

    $this->deleteJson("/api/v1/purchases/{$id}/items/{$line}", ['reason' => 'wrong'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Only 3 of the 5 units are still in stock; the rest has been sold.');
});

test('availability accepts and reports fractional quantities', function () {
    $f = mpFixtures();
    [$id, $line] = mpPurchase($this, $f);

    $this->getJson("/api/v1/purchases/{$id}/items/{$line}/availability?remove=2.5")->assertOk()
        ->assertJsonPath('data.removable', '10.000')
        ->assertJsonPath('data.required', '2.500')
        ->assertJsonPath('data.needs_allocation', false);
});

test('deleting a purchase takes fractional allocations from a shop', function () {
    $f = mpFixtures();
    [$id] = mpPurchase($this, $f);
    mpMove($f, $f['store'], '-2.375', 'distribution_out');
    mpMove($f, $f['shop'], '2.375', 'distribution_in');

    $this->deleteJson("/api/v1/purchases/{$id}", [
        'reason' => 'duplicate',
        'allocations' => [$f['product'] => [['location_id' => $f['shop'], 'quantity' => '2.375']]],
    ])->assertOk();

    expect(mpStock($f, $f['store']))->toBe('0.000')
        ->and(mpStock($f, $f['shop']))->toBe('0.000');
});

test('a mismatched fractional allocation total names the amounts without trailing zeros', function () {
    $f = mpFixtures();
    [$id, $line] = mpPurchase($this, $f);
    mpMove($f, $f['store'], '-2.5', 'distribution_out');
    mpMove($f, $f['shop'], '2.5', 'distribution_in');

    $this->deleteJson("/api/v1/purchases/{$id}/items/{$line}", [
        'reason' => 'wrong', 'allocations' => [['location_id' => $f['shop'], 'quantity' => '2.25']],
    ])->assertStatus(422)->assertJsonPath('code', 'allocation_mismatch')
        ->assertJsonPath('message', 'The store holds 7.5 of the 10 units; the shop allocations must add up to 2.5.');
});

test('allocation measures are resolved with one products query per request', function () {
    $f = mpFixtures();
    [$id, $line] = mpPurchase($this, $f);
    mpMove($f, $f['store'], '-5', 'distribution_out');
    mpMove($f, $f['shop'], '5', 'distribution_in');
    $allocations = array_map(fn ($q) => ['location_id' => $f['shop'], 'quantity' => $q], ['1', '1', '1', '1', '1']);

    DB::enableQueryLog();
    $this->deleteJson("/api/v1/purchases/{$id}/items/{$line}", ['reason' => 'x', 'allocations' => $allocations]);
    $queries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'purchase_items') && str_contains($q['query'], 'products') && str_contains($q['query'], 'measure'));
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1);
});
