<?php

use App\Models\Role;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Subscription\Entitlements;
use Illuminate\Support\Facades\DB;

/* Stationery Phase 2, P2-5: bulk and customer prices (spec 2026-12-18-stationery-phase2-design.md). */

require_once __DIR__.'/stationery_helpers.php';

/** Print A4 at 200 with tiers 100+ at 150 and 500+ at 120; paper with a ream of 500 at 12,000 (retail 25); a school client. */
function prSetup(): array
{
    [$b, $admin, $shop] = svBusiness();
    DB::table('businesses')->where('id', $b->id)->update(['modules' => json_encode(['customers'])]);
    Entitlements::forget($b->fresh());
    stHeaders($admin);
    $cat = test()->postJson('/api/v1/categories', ['name' => 'Paper '.uniqid()])->json('data.id');
    $paper = test()->postJson('/api/v1/products', ['category_id' => $cat, 'name' => 'A4 Paper', 'unit' => 'sheet', 'wholesale_price' => 25, 'retail_price' => 25,
        'pack_name' => 'Ream', 'pack_size' => 500, 'pack_price' => 12000])->assertCreated()->json('data.id');
    test()->postJson('/api/v1/purchases', ['purchase_date' => today()->toDateString(), 'location_id' => $shop,
        'items' => [['product_id' => $paper, 'quantity' => 5000, 'unit_cost' => 18]]])->assertCreated();
    $print = test()->postJson('/api/v1/services', ['name' => 'Print A4', 'activity' => 'printing', 'charge_unit' => 'page', 'price' => 200,
        'tiers' => [['min_quantity' => 500, 'price' => 120], ['min_quantity' => 100, 'price' => 150]]])
        ->assertCreated()->assertJsonPath('data.tiers.0.min_quantity', 100)->assertJsonPath('data.tiers.1.price', '120.00')->json('data.id');
    $school = test()->postJson('/api/v1/clients', ['name' => 'Mwanza Secondary', 'location_id' => $shop])->assertCreated()->json('data.id');

    return [$b, $admin, $shop, $paper, $print, $school];
}

function prSaleTotal(int $shop, array $body): string
{
    return test()->postJson('/api/v1/sales', array_merge(['location_id' => $shop, 'payment_method' => 'cash', 'sale_date' => today()->toDateString()], $body))
        ->assertCreated()->json('data.total_amount');
}

it('charges the bulk tier the quantity reaches', function () {
    [, , $shop, , $print] = prSetup();
    expect(prSaleTotal($shop, ['services' => [['service_id' => $print, 'quantity' => 99]]]))->toBe('19800.00')   // 99 × 200
        ->and(prSaleTotal($shop, ['services' => [['service_id' => $print, 'quantity' => 100]]]))->toBe('15000.00')  // 100 × 150
        ->and(prSaleTotal($shop, ['services' => [['service_id' => $print, 'quantity' => 600]]]))->toBe('72000.00'); // 600 × 120
});

it('charges a client their agreed price, or the bulk tier when that is lower', function () {
    [, , $shop, $paper, $print, $school] = prSetup();
    $this->postJson("/api/v1/clients/{$school}/prices", ['service_id' => $print, 'price' => 130])->assertCreated()->assertJsonPath('data.price', '130.00');
    $this->postJson("/api/v1/clients/{$school}/prices", ['product_id' => $paper, 'price' => 20])->assertCreated();

    expect(prSaleTotal($shop, ['client_id' => $school, 'services' => [['service_id' => $print, 'quantity' => 50]]]))->toBe('6500.00')    // 50 × 130 (customer)
        ->and(prSaleTotal($shop, ['client_id' => $school, 'services' => [['service_id' => $print, 'quantity' => 500]]]))->toBe('60000.00') // 500 × 120 (bulk is lower)
        ->and(prSaleTotal($shop, ['services' => [['service_id' => $print, 'quantity' => 50]]]))->toBe('10000.00')                          // no client: 200
        // Paper: 10 sheets at 20; a ream at 20 × 500 = 10,000 instead of 12,000.
        ->and(prSaleTotal($shop, ['client_id' => $school, 'items' => [['product_id' => $paper, 'quantity' => 10]]]))->toBe('200.00')
        ->and(prSaleTotal($shop, ['client_id' => $school, 'items' => [['product_id' => $paper, 'quantity' => 1, 'unit' => 'pack']]]))->toBe('10000.00');

    // Changing the agreed price replaces it; removing it goes back to the normal price.
    $id = $this->postJson("/api/v1/clients/{$school}/prices", ['service_id' => $print, 'price' => 140])->json('data.id');
    $this->getJson("/api/v1/clients/{$school}/prices")->assertOk()->assertJsonCount(2, 'data');
    $this->deleteJson("/api/v1/clients/{$school}/prices/{$id}")->assertNoContent();
    // (60, not 50: the same sale twice within 10 seconds is refused as a duplicate.)
    expect(prSaleTotal($shop, ['client_id' => $school, 'services' => [['service_id' => $print, 'quantity' => 60]]]))->toBe('12000.00');
});

it('quotes customer orders at the client and bulk prices', function () {
    [, , , $paper, $print, $school] = prSetup();
    $this->postJson("/api/v1/clients/{$school}/prices", ['service_id' => $print, 'price' => 130])->assertCreated();
    $this->postJson('/api/v1/orders', ['client_id' => $school, 'items' => [['product_id' => $paper, 'quantity' => 2, 'unit' => 'pack']],
        'services' => [['service_id' => $print, 'quantity' => 40], ['service_id' => $print, 'quantity' => 1000]]])
        ->assertCreated()->assertJsonPath('data.lines.1.unit_price', '130.00')->assertJsonPath('data.lines.2.unit_price', '120.00')
        ->assertJsonPath('data.total', '149200.00');   // 2 × 12,000 + 40 × 130 + 1,000 × 120
});

it('keeps price changes to the right permission, and a client\'s prices to their shop', function () {
    [$b, , $shop, $paper, $print, $school] = prSetup();
    $role = fn (array $p) => BusinessContext::run($b, fn () => Role::create(['name' => 'R '.uniqid(), 'base_role' => 'admin', 'permissions' => $p, 'is_builtin' => false]));
    $productsOnly = User::factory()->admin()->create(['business_id' => $b->id, 'role_id' => $role(['products.set_prices', 'products.manage'])->id]);
    stHeaders($productsOnly);
    $this->postJson("/api/v1/clients/{$school}/prices", ['service_id' => $print, 'price' => 1])->assertForbidden()->assertJsonPath('permission', 'services.manage');
    $this->postJson("/api/v1/clients/{$school}/prices", ['product_id' => $paper, 'price' => 1])->assertCreated();
    $this->putJson("/api/v1/services/{$print}", ['tiers' => []])->assertForbidden();

    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);
    stHeaders($seller);
    $this->getJson("/api/v1/clients/{$school}/prices")->assertOk()->assertJsonCount(1, 'data');
    $this->postJson("/api/v1/clients/{$school}/prices", ['product_id' => $paper, 'price' => 0])->assertForbidden();
    $this->postJson("/api/v1/clients/{$school}/prices", ['product_id' => $paper, 'service_id' => $print, 'price' => 1])->assertUnprocessable();
});

it('replaces a service\'s tiers and refuses a repeated minimum', function () {
    [, , , , $print] = prSetup();
    $this->putJson("/api/v1/services/{$print}", ['tiers' => [['min_quantity' => 50, 'price' => 180]]])->assertOk()
        ->assertJsonCount(1, 'data.tiers')->assertJsonPath('data.tiers.0.min_quantity', 50);
    $this->putJson("/api/v1/services/{$print}", ['tiers' => [['min_quantity' => 50, 'price' => 180], ['min_quantity' => 50, 'price' => 170]]])
        ->assertUnprocessable()->assertJsonValidationErrors('tiers.0.min_quantity');
    $this->putJson("/api/v1/services/{$print}", ['tiers' => [['min_quantity' => 1, 'price' => 180]]])->assertUnprocessable();
});

it('re-prices a quotation for a new customer even when its lines are not sent', function () {
    [, , $shop, , $print, $school] = prSetup();
    $this->postJson("/api/v1/clients/{$school}/prices", ['service_id' => $print, 'price' => 130])->assertCreated();
    $walkIn = $this->postJson('/api/v1/clients', ['name' => 'Walk-in', 'location_id' => $shop])->json('data.id');
    $id = $this->postJson('/api/v1/orders', ['client_id' => $school, 'services' => [['service_id' => $print, 'quantity' => 50]]])
        ->assertCreated()->assertJsonPath('data.total', '6500.00')->json('data.id');

    $this->putJson("/api/v1/orders/{$id}", ['client_id' => $walkIn])->assertOk()
        ->assertJsonPath('data.client_id', $walkIn)->assertJsonPath('data.total', '10000.00')->assertJsonPath('data.lines.0.unit_price', '200.00');
});
