<?php

use App\Models\Business;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\GrossProfit;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/* Stationery stage 3: services, material recipes, mixed sales, duplex and revert (spec 2026-12-18). */

require_once __DIR__.'/stationery_helpers.php';

/** A single-shop stationery business: [business, admin, shop id]. */
function svBusiness(): array
{
    [$b, $admin] = stCreate(['single_shop' => true, 'shops' => ['Shop'], 'store_name' => null,
        'start' => 'payment', 'payment' => ['billing_cycle' => 'monthly', 'amount' => 40000, 'payment_method' => 'cash', 'paid_at' => now()->toDateString()]]);
    $shop = BusinessContext::run($b, fn () => DB::table('locations')->where('type', 'shop')->value('id'));

    return [$b, $admin, $shop];
}

/** A product bought into the shop: $qty units at $cost each. */
function svStocked(User $admin, int $shop, string $name, int $qty, float $cost, float $price = 100): int
{
    $h = stHeaders($admin);
    $cat = test()->postJson('/api/v1/categories', ['name' => 'Cat '.uniqid()], $h)->assertCreated()->json('data.id');
    $id = test()->postJson('/api/v1/products', ['category_id' => $cat, 'name' => $name.' '.uniqid(), 'wholesale_price' => $price, 'retail_price' => $price], $h)
        ->assertCreated()->json('data.id');
    test()->postJson('/api/v1/purchases', ['purchase_date' => now()->toDateString(), 'location_id' => $shop,
        'items' => [['product_id' => $id, 'quantity' => $qty, 'unit_cost' => $cost]]], $h)->assertCreated();

    return $id;
}

function svStock(Business $b, int $productId): float
{
    return (float) BusinessContext::run($b, fn () => DB::table('stock_movements')->where('product_id', $productId)->sum('quantity'));
}

function svSale(int $shop, array $body): TestResponse
{
    return test()->postJson('/api/v1/sales', array_merge(['location_id' => $shop, 'payment_method' => 'cash', 'sale_date' => now()->toDateString()], $body));
}

it('lets services.manage set up a service with its recipe; a seller lists it but cannot change it', function () {
    [$b, $admin, $shop] = svBusiness();
    $spiral = svStocked($admin, $shop, 'Spiral 12mm', 10, 200);
    $cover = svStocked($admin, $shop, 'Transparency A4', 10, 150);

    $id = $this->postJson('/api/v1/services', ['name' => 'Binding 12 mm', 'activity' => 'binding', 'charge_unit' => 'document', 'price' => 1500,
        'materials' => [['product_id' => $spiral, 'quantity' => 1], ['product_id' => $cover, 'quantity' => 2]]], stHeaders($admin))
        ->assertCreated()->assertJsonPath('data.materials.1.quantity', '2.000')->json('data.id');

    // Pieces are used whole.
    $this->postJson('/api/v1/services', ['name' => 'Half', 'activity' => 'binding', 'charge_unit' => 'document', 'price' => 1,
        'materials' => [['product_id' => $spiral, 'quantity' => 0.5]]], stHeaders($admin))
        ->assertUnprocessable()->assertJsonValidationErrors('materials.0.quantity');

    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);
    $this->getJson('/api/v1/services?for_sale=1', stHeaders($seller))->assertOk()
        ->assertJsonPath('data.0.id', $id)->assertJsonMissingPath('data.0.material_cost');
    $this->putJson("/api/v1/services/{$id}", ['price' => 1], stHeaders($seller))
        ->assertForbidden()->assertJsonPath('permission', 'services.manage');
});

it('keeps services to stationery businesses', function () {
    $retailAdmin = User::factory()->admin()->create(['business_id' => 1]);
    $this->getJson('/api/v1/services', stHeaders($retailAdmin))->assertForbidden();
});

it('sells a service and a product together: materials leave stock once, at average cost', function () {
    [$b, $admin, $shop] = svBusiness();
    $spiral = svStocked($admin, $shop, 'Spiral 12mm', 10, 200);
    $cover = svStocked($admin, $shop, 'Transparency A4', 10, 150);
    $pen = svStocked($admin, $shop, 'Pen', 10, 300, 500);
    $service = $this->postJson('/api/v1/services', ['name' => 'Binding', 'activity' => 'binding', 'charge_unit' => 'document', 'price' => 1500,
        'materials' => [['product_id' => $spiral, 'quantity' => 1], ['product_id' => $cover, 'quantity' => 2]]], stHeaders($admin))->json('data.id');

    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);
    stHeaders($seller);
    $sale = svSale($shop, ['items' => [['product_id' => $pen, 'quantity' => 1]], 'services' => [['service_id' => $service, 'quantity' => 3]]])
        ->assertCreated();
    expect($sale->json('data.total_amount'))->toBe('5000.00'); // pen 500 + 3 × 1,500

    expect(svStock($b, $spiral))->toBe(7.0)->and(svStock($b, $cover))->toBe(4.0)->and(svStock($b, $pen))->toBe(9.0);
    $line = BusinessContext::run($b, fn () => DB::table('sale_services')->where('sale_id', $sale->json('data.id'))->first());
    expect((float) $line->material_cost)->toBe(1500.0); // 3 × (200 + 2 × 150)

    // The sale shows the service line, without its cost.
    $this->getJson('/api/v1/sales/'.$sale->json('data.id'))->assertOk()
        ->assertJsonPath('data.services.0.service_id', $service)->assertJsonPath('data.services.0.quantity', '3.000')
        ->assertJsonMissingPath('data.services.0.material_cost');

    // Profit: pen 500 − 300, services 4,500 − 1,500.
    $profit = BusinessContext::run($b, fn () => GrossProfit::sum(fn ($q) => $q->where('sales.id', $sale->json('data.id'))));
    expect($profit)->toBe(3200.0);
    stHeaders($admin);
    $this->getJson('/api/v1/reports/pnl?from='.now()->toDateString().'&to='.now()->toDateString())->assertOk()
        ->assertJsonPath('data.revenue', '5000.00')->assertJsonPath('data.cost_of_goods_sold', '1800.00')->assertJsonPath('data.gross_profit', '3200.00');
});

it('uses one sheet for two sides on a duplex line, and charges per side', function () {
    [$b, $admin, $shop] = svBusiness();
    $paper = svStocked($admin, $shop, 'A4 Paper', 100, 20);
    $service = $this->postJson('/api/v1/services', ['name' => 'Print A4 B/W', 'activity' => 'printing', 'charge_unit' => 'page', 'price' => 200,
        'materials' => [['product_id' => $paper, 'quantity' => 1, 'per_sheet' => true]]], stHeaders($admin))
        ->assertJsonPath('data.has_per_sheet', true)->json('data.id');

    $sale = svSale($shop, ['services' => [['service_id' => $service, 'quantity' => 5, 'duplex' => true]]])->assertCreated();
    expect($sale->json('data.total_amount'))->toBe('1000.00')   // 5 sides × 200
        ->and(svStock($b, $paper))->toBe(97.0);                  // ceil(5 ÷ 2) = 3 sheets

    svSale($shop, ['services' => [['service_id' => $service, 'quantity' => 5]]])->assertCreated();
    expect(svStock($b, $paper))->toBe(92.0);                     // single-sided: 5 sheets
});

it('gives back the products and the service materials when the sale is reverted', function () {
    [$b, $admin, $shop] = svBusiness();
    $pouch = svStocked($admin, $shop, 'A4 Pouch', 20, 250);
    $pen = svStocked($admin, $shop, 'Pen', 10, 300, 500);
    $service = $this->postJson('/api/v1/services', ['name' => 'Lamination A4', 'activity' => 'lamination', 'charge_unit' => 'piece', 'price' => 1000,
        'materials' => [['product_id' => $pouch, 'quantity' => 1]]], stHeaders($admin))->json('data.id');

    $saleId = svSale($shop, ['items' => [['product_id' => $pen, 'quantity' => 2]], 'services' => [['service_id' => $service, 'quantity' => 4]]])
        ->assertCreated()->json('data.id');
    expect(svStock($b, $pouch))->toBe(16.0)->and(svStock($b, $pen))->toBe(8.0);

    $this->postJson("/api/v1/sales/{$saleId}/revert", ['reason' => 'Entered by mistake'])->assertOk();
    expect(svStock($b, $pouch))->toBe(20.0)->and(svStock($b, $pen))->toBe(10.0);
    $types = BusinessContext::run($b, fn () => DB::table('stock_movements')->where('product_id', $pouch)->orderBy('id')->pluck('movement_type')->all());
    expect($types)->toBe(['purchase', 'service_use', 'service_use_revert']);
    $this->postJson("/api/v1/sales/{$saleId}/revert", ['reason' => 'Again'])->assertForbidden();
    expect(svStock($b, $pouch))->toBe(20.0);
});

it('does not sell a service whose activity is off, or that is inactive', function () {
    [, $admin, $shop] = svBusiness();
    $h = stHeaders($admin);
    $scan = $this->postJson('/api/v1/services', ['name' => 'Scan', 'activity' => 'scanning', 'charge_unit' => 'page', 'price' => 300], $h)->json('data.id');
    $typing = $this->postJson('/api/v1/services', ['name' => 'Typing', 'activity' => 'typing', 'charge_unit' => 'page', 'price' => 1000, 'is_active' => false], $h)->json('data.id');

    $this->putJson('/api/v1/services/activities', ['off' => ['scanning']], $h)->assertOk()
        ->assertJsonFragment(['code' => 'scanning', 'label' => 'Scanning', 'is_on' => false, 'services' => 1]);
    $this->getJson('/api/v1/services?for_sale=1', $h)->assertOk()->assertJsonCount(0, 'data');

    svSale($shop, ['services' => [['service_id' => $scan, 'quantity' => 1]]])->assertUnprocessable()->assertJsonValidationErrors('services.0.service_id');
    svSale($shop, ['services' => [['service_id' => $typing, 'quantity' => 1]]])->assertUnprocessable()->assertJsonValidationErrors('services.0.service_id');

    // Back on: it sells again.
    $this->putJson('/api/v1/services/activities', ['off' => []], $h)->assertOk();
    svSale($shop, ['services' => [['service_id' => $scan, 'quantity' => 2]]])->assertCreated()->assertJsonPath('data.total_amount', '600.00');
});

it('still needs at least one line on a sale', function () {
    [, $admin, $shop] = svBusiness();
    stHeaders($admin);
    svSale($shop, ['items' => [], 'services' => []])->assertUnprocessable()->assertJsonValidationErrors(['items', 'services']);
});
