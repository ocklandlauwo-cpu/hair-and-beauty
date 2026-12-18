<?php

use App\Models\Business;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;

/* Stationery stage 2: packs and weighted-average cost (spec 2026-12-18-stationery-business-design.md). */

require_once __DIR__.'/stationery_helpers.php';

/** A single-shop stationery business: [business, admin headers, shop id]. */
function spBusiness(): array
{
    [$b, $admin] = stCreate(['single_shop' => true, 'shops' => ['Shop'], 'store_name' => null,
        'start' => 'payment', 'payment' => ['billing_cycle' => 'monthly', 'amount' => 40000, 'payment_method' => 'cash', 'paid_at' => now()->toDateString()]]);
    $shop = BusinessContext::run($b, fn () => DB::table('locations')->where('type', 'shop')->value('id'));

    return [$b, stHeaders($admin), $shop];
}

function spCategory(array $h): int
{
    return test()->postJson('/api/v1/categories', ['name' => 'Paper '.uniqid()], $h)->assertCreated()->json('data.id');
}

function spProduct(array $h, array $over = []): int
{
    return test()->postJson('/api/v1/products', array_merge([
        'category_id' => spCategory($h), 'name' => 'A4 Paper '.uniqid(), 'unit' => 'sheet',
        'wholesale_price' => 30, 'retail_price' => 30,
        'pack_name' => 'ream', 'pack_size' => 500, 'pack_price' => 12000,
        'brand' => 'Double A', 'specification' => '80 GSM', 'size' => 'A4', 'usage' => 'both',
    ], $over), $h)->assertCreated()->json('data.id');
}

function spStock(Business $b, int $productId): float
{
    return (float) BusinessContext::run($b, fn () => DB::table('stock_movements')->where('product_id', $productId)->sum('quantity'));
}

function spAvg(Business $b, int $productId): float
{
    return (float) BusinessContext::run($b, fn () => DB::table('products')->where('id', $productId)->value('avg_cost'));
}

it('keeps a pack on a product, with a pack price that divides exactly into a unit price', function () {
    [, $h] = spBusiness();
    $id = spProduct($h);
    $this->getJson("/api/v1/products/{$id}", $h)->assertOk()
        ->assertJsonPath('data.pack_name', 'ream')->assertJsonPath('data.pack_size', 500)
        ->assertJsonPath('data.pack_price', '12000.00')->assertJsonPath('data.specification', '80 GSM');

    // 7,000 for 3 is 2,333.33… a piece: refused.
    $this->postJson('/api/v1/products', ['category_id' => spCategory($h), 'name' => 'Odd', 'wholesale_price' => 1, 'retail_price' => 1,
        'pack_name' => 'pack', 'pack_size' => 3, 'pack_price' => 7000], $h)
        ->assertUnprocessable()->assertJsonValidationErrors('pack_price');
    // A pack needs all three fields.
    $this->postJson('/api/v1/products', ['category_id' => spCategory($h), 'name' => 'Half', 'wholesale_price' => 1, 'retail_price' => 1,
        'pack_name' => 'box'], $h)->assertUnprocessable()->assertJsonValidationErrors(['pack_size', 'pack_price']);
});

it('changes or removes a pack only as a whole', function () {
    [, $h] = spBusiness();
    $id = spProduct($h);
    // One field alone would skip the exact-price check (7 into 12,000 is not exact) or break the pack.
    $this->patchJson("/api/v1/products/{$id}", ['pack_size' => 7], $h)
        ->assertUnprocessable()->assertJsonValidationErrors('pack_name');
    $this->patchJson("/api/v1/products/{$id}", ['pack_name' => null], $h)
        ->assertUnprocessable()->assertJsonValidationErrors('pack_name');
    $this->patchJson("/api/v1/products/{$id}", ['pack_name' => 'box', 'pack_size' => 400, 'pack_price' => 12000], $h)
        ->assertOk()->assertJsonPath('data.pack_size', 400);
    $this->patchJson("/api/v1/products/{$id}", ['pack_name' => null, 'pack_size' => null, 'pack_price' => null], $h)
        ->assertOk()->assertJsonPath('data.pack_size', null);
});

it('refuses stationery product fields on a retail business', function () {
    $admin = User::factory()->admin()->create();
    $h = stHeaders($admin);
    $cat = test()->postJson('/api/v1/categories', ['name' => 'Hair '.uniqid()], $h)->json('data.id');
    $this->postJson('/api/v1/products', ['category_id' => $cat, 'name' => 'Wig', 'wholesale_price' => 1, 'retail_price' => 1,
        'pack_name' => 'box', 'pack_size' => 10, 'pack_price' => 100], $h)
        ->assertUnprocessable()->assertJsonValidationErrors('pack_name');
});

it('buys in packs: stock in base units, cost per base unit, weighted average', function () {
    [$b, $h, $shop] = spBusiness();
    $id = spProduct($h);

    // 2 reams at 12,500 a ream = 1,000 sheets at 25.
    $this->postJson('/api/v1/purchases', ['purchase_date' => now()->toDateString(), 'location_id' => $shop,
        'items' => [['product_id' => $id, 'quantity' => 2, 'unit' => 'pack', 'unit_cost' => 12500]]], $h)->assertCreated();
    expect(spStock($b, $id))->toBe(1000.0)->and(spAvg($b, $id))->toBe(25.0);

    // 500 more sheets at 31: (1000 × 25 + 500 × 31) ÷ 1500 = 27.
    $this->postJson('/api/v1/purchases', ['purchase_date' => now()->toDateString(), 'location_id' => $shop,
        'items' => [['product_id' => $id, 'quantity' => 500, 'unit_cost' => 31]]], $h)->assertCreated();
    expect(spStock($b, $id))->toBe(1500.0)->and(spAvg($b, $id))->toBe(27.0);
});

it('sells in packs at the pack price, costed at the average', function () {
    [$b, $h, $shop] = spBusiness();
    $id = spProduct($h);
    $this->postJson('/api/v1/purchases', ['purchase_date' => now()->toDateString(), 'location_id' => $shop,
        'items' => [['product_id' => $id, 'quantity' => 4, 'unit' => 'pack', 'unit_cost' => 10000]]], $h)->assertCreated();

    $sale = $this->postJson('/api/v1/sales', ['location_id' => $shop, 'payment_method' => 'cash', 'sale_date' => now()->toDateString(),
        'items' => [['product_id' => $id, 'quantity' => 1, 'unit' => 'pack'], ['product_id' => $id, 'quantity' => 10]]], $h)
        ->assertCreated();
    expect($sale->json('data.total_amount'))->toBe('12300.00'); // 1 ream 12,000 + 10 sheets × 30

    $items = BusinessContext::run($b, fn () => DB::table('sale_items')->where('sale_id', $sale->json('data.id'))->orderBy('id')->get());
    expect((float) $items[0]->quantity)->toBe(500.0)
        ->and((float) $items[0]->unit_price)->toBe(24.0)
        ->and((float) $items[0]->unit_cost)->toBe(20.0)   // average: 10,000 ÷ 500
        ->and(spStock($b, $id))->toBe(1490.0);
});

it('refuses packs for a product without one', function () {
    [, $h, $shop] = spBusiness();
    $id = spProduct($h, ['pack_name' => null, 'pack_size' => null, 'pack_price' => null]);
    $this->postJson('/api/v1/purchases', ['purchase_date' => now()->toDateString(), 'location_id' => $shop,
        'items' => [['product_id' => $id, 'quantity' => 1, 'unit' => 'pack', 'unit_cost' => 100]]], $h)
        ->assertUnprocessable()->assertJsonValidationErrors('items.0.unit');
});
