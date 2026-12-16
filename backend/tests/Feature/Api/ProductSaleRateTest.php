<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/** Two shops; product A sells 30 units (shop 1: 20 in range, 10 out of range... see body), B and C fewer. */
function srFixtures(): array
{
    $catId = DB::table('categories')->insertGetId(['name' => 'SrCat'.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
    $shop1 = DB::table('locations')->insertGetId(['name' => 'SrShop1'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $shop2 = DB::table('locations')->insertGetId(['name' => 'SrShop2'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $admin = User::factory()->admin()->create();
    $product = fn (string $name) => DB::table('products')->insertGetId(['category_id' => $catId, 'name' => $name.uniqid(), 'wholesale_price' => 1000, 'retail_price' => 1000, 'created_at' => now(), 'updated_at' => now()]);
    $a = $product('SrA');
    $b = $product('SrB');
    $c = $product('SrC');

    $sell = function (int $shop, int $productId, float $qty, float $price, string $date, bool $reverted = false) use ($admin) {
        $saleId = DB::table('sales')->insertGetId(['location_id' => $shop, 'sold_by' => $admin->id, 'payment_method' => 'cash', 'total_amount' => $qty * $price, 'discount_amount' => 0, 'is_reverted' => $reverted, 'sale_date' => $date, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sale_items')->insert(['sale_id' => $saleId, 'product_id' => $productId, 'quantity' => $qty, 'unit_price' => $price, 'unit_cost' => 500, 'price_tier' => 'retail', 'created_at' => now()]);
    };
    // A fixed past window nobody else's data is likely to use.
    $from = '2019-03-01';
    $to = '2019-03-31';
    $sell($shop1, $a, 6, 1000, '2019-03-05');   // A shop1: 6 units, 6,000
    $sell($shop2, $a, 2, 1000, '2019-03-06');   // A shop2: 2 units, 2,000
    $sell($shop1, $b, 2, 5000, '2019-03-10');   // B shop1: 2 units, 10,000
    $sell($shop1, $c, 9, 1000, '2019-04-02');   // C: out of range
    $sell($shop1, $c, 50, 1000, '2019-03-12', true); // C: reverted, ignored

    return compact('shop1', 'shop2', 'admin', 'a', 'b', 'c', 'from', 'to');
}

it('gives each product its share of units and revenue in the range, all shops', function () {
    $f = srFixtures();
    Sanctum::actingAs($f['admin']);

    $res = $this->getJson("/api/v1/reports/product-sale-rate?from={$f['from']}&to={$f['to']}")->assertOk();
    $rows = collect($res->json('data'))->keyBy('product_id');

    // Only this test's products sold in March 2019 (other dev data may exist; assert on ours and on totals consistency).
    $a = $rows[$f['a']];
    $b = $rows[$f['b']];
    expect($rows->has($f['c']))->toBeFalse();
    expect((float) $a['units_sold'])->toBe(8.0)
        ->and((float) $a['revenue'])->toBe(8000.0)
        ->and((float) $b['units_sold'])->toBe(2.0)
        ->and((float) $b['revenue'])->toBe(10000.0);

    $totalUnits = (float) $res->json('meta.total_units');
    $totalRevenue = (float) $res->json('meta.total_revenue');
    expect((float) $a['units_pct'])->toBe(round(8 / $totalUnits * 100, 2))
        ->and((float) $b['revenue_pct'])->toBe(round(10000 / $totalRevenue * 100, 2));
    expect(round($rows->sum(fn ($r) => (float) $r['units_pct']), 0))->toBe(100.0);

    // Ranked by units sold, most first.
    $units = collect($res->json('data'))->pluck('units_sold')->map(fn ($u) => (float) $u)->all();
    $sorted = $units;
    rsort($sorted);
    expect($units)->toBe($sorted);
});

it('filters by shop', function () {
    $f = srFixtures();
    Sanctum::actingAs($f['admin']);

    $res = $this->getJson("/api/v1/reports/product-sale-rate?from={$f['from']}&to={$f['to']}&location_id={$f['shop1']}")->assertOk();
    $rows = collect($res->json('data'))->keyBy('product_id');
    expect($rows)->toHaveCount(2)
        ->and((float) $rows[$f['a']]['units_sold'])->toBe(6.0)
        ->and((float) $rows[$f['a']]['units_pct'])->toBe(75.0)        // 6 of 8 units
        ->and((float) $rows[$f['b']]['revenue_pct'])->toBe(62.5)      // 10,000 of 16,000
        ->and($res->json('meta.total_units'))->toBe('8.00')
        ->and($res->json('meta.total_revenue'))->toBe('16000.00')
        ->and($res->json('meta.sales_count'))->toBe(2);
});

it('validates the range and is admin only', function () {
    $f = srFixtures();
    Sanctum::actingAs($f['admin']);
    $this->getJson('/api/v1/reports/product-sale-rate?from=2019-03-10&to=2019-03-01')->assertUnprocessable();
    $this->getJson('/api/v1/reports/product-sale-rate')->assertUnprocessable();

    Sanctum::actingAs(User::factory()->seller()->create(['location_id' => $f['shop1']]));
    $this->getJson("/api/v1/reports/product-sale-rate?from={$f['from']}&to={$f['to']}")->assertForbidden();
});
