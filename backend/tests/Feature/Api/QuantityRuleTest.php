<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * Project 5, Task 3: one quantity rule on every endpoint that takes a stock quantity.
 * Every request is made as an admin of business 1 with measured_products switched on.
 */

const QTY_ENDPOINTS = [
    'create purchase', 'add purchase line', 'edit purchase line', 'purchase correction allocations',
    'delete purchase allocations',
    'create distribution', 'confirm distribution', 'stock adjust', 'sale', 'saloon sale',
];

/** Field the 422 must name for each endpoint. */
const QTY_FIELD = [
    'create purchase' => 'items.0.quantity',
    'add purchase line' => 'quantity',
    'edit purchase line' => 'quantity',
    'purchase correction allocations' => 'allocations.0.quantity',
    'delete purchase allocations' => 'allocations.{product}.0.quantity',
    'create distribution' => 'items.0.quantity_sent',
    'confirm distribution' => 'items.0.quantity_received',
    'stock adjust' => 'new_quantity',
    'sale' => 'items.0.quantity',
    'saloon sale' => 'product_quantity',
];

function qtyFixtures(string $measure): array
{
    DB::table('businesses')->where('id', 1)->update([
        'is_active' => true,
        'plan_id' => Plan::where('code', 'professional')->value('id'),
        'modules' => json_encode(Business::MODULES),
        'trial_ends_at' => now()->addDays(30)->toDateString(),
    ]);

    $now = now();
    $store = DB::table('locations')->insertGetId(['name' => 'QStore'.uniqid(), 'type' => 'store', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $shop = DB::table('locations')->insertGetId(['name' => 'QShop'.uniqid(), 'type' => 'shop', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $cat = DB::table('categories')->insertGetId(['name' => 'QCat'.uniqid(), 'created_at' => $now, 'updated_at' => $now]);
    $product = DB::table('products')->insertGetId([
        'category_id' => $cat, 'name' => 'QProd '.uniqid(), 'measure' => $measure,
        'wholesale_price' => 8000, 'retail_price' => 12000, 'created_at' => $now, 'updated_at' => $now,
    ]);

    app('auth')->forgetGuards();
    $admin = User::factory()->admin()->create();
    $seller = User::factory()->seller()->create(['location_id' => $shop]);
    Sanctum::actingAs($admin);

    foreach ([$store, $shop] as $location) {
        DB::table('stock_movements')->insert([
            'product_id' => $product, 'location_id' => $location, 'movement_type' => 'purchase', 'quantity' => '50',
            'reference_type' => 'test', 'reference_id' => 1, 'unit_cost' => 500, 'performed_by' => $admin->id, 'created_at' => $now,
        ]);
    }

    DB::statement("SELECT set_config('app.role', 'admin', false)");
    $provider = DB::table('providers')->insertGetId(['name' => 'QProvider', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $service = DB::table('saloon_services')->insertGetId(['name' => 'QService', 'uses_product' => true, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    DB::unprepared('RESET app.role');

    return compact('store', 'shop', 'product', 'admin', 'seller', 'provider', 'service');
}

/** The purchase the last purchase-endpoint call worked on: [purchase id, line id] (null for other endpoints). */
function qtyLastPurchase(?array $set = null): ?array
{
    static $last = null;
    if ($set !== null) {
        $last = $set;
    }

    return $last;
}

/**
 * A purchase of 5 into the store, so there is a line to edit or correct. With $allocateQty the store
 * is then drawn down to hold exactly 5 - $allocateQty, so removing the line needs $allocateQty from the shop.
 */
function qtyPurchaseLine($test, array $f, ?string $allocateQty = null): array
{
    $response = $test->postJson('/api/v1/purchases', [
        'location_id' => $f['store'], 'purchase_date' => today()->toDateString(),
        'items' => [['product_id' => $f['product'], 'quantity' => 5, 'unit_cost' => 500]],
    ])->assertCreated();
    $purchaseId = $response->json('data.id');

    DB::statement("SELECT set_config('app.role', 'admin', false)");
    $line = DB::table('purchase_items')->where('purchase_id', $purchaseId)->value('id');
    if ($allocateQty !== null) {
        $stock = (string) DB::table('stock_movements')->where('product_id', $f['product'])->where('location_id', $f['store'])->sum('quantity');
        DB::table('stock_movements')->insert([
            'product_id' => $f['product'], 'location_id' => $f['store'], 'movement_type' => 'adjustment',
            'quantity' => bcsub(bcsub('5', $allocateQty, 3), $stock, 3), 'reference_type' => 'test', 'reference_id' => 1,
            'unit_cost' => 500, 'performed_by' => $f['admin']->id, 'created_at' => now(),
        ]);
    }
    DB::unprepared('RESET app.role');
    qtyLastPurchase([$purchaseId, $line]);

    return [$purchaseId, $line];
}

/** @return array{0: int, 1: int} distribution id, item id */
function qtyDistributionItem(array $f): array
{
    $now = now();
    DB::statement("SELECT set_config('app.role', 'admin', false)");
    $distribution = DB::table('distributions')->insertGetId([
        'from_location_id' => $f['store'], 'to_location_id' => $f['shop'], 'distributed_by' => $f['admin']->id,
        'status' => 'pending', 'distributed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);

    $item = DB::table('distribution_items')->insertGetId([
        'distribution_id' => $distribution, 'product_id' => $f['product'], 'quantity_sent' => 1,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    DB::unprepared('RESET app.role');

    return [$distribution, $item];
}

/** Sends $qty to the named endpoint and returns the response. */
function qtyCall($test, string $endpoint, array $f, string $qty)
{
    switch ($endpoint) {
        case 'create purchase':
            return $test->postJson('/api/v1/purchases', [
                'location_id' => $f['shop'], 'purchase_date' => today()->toDateString(),
                'items' => [['product_id' => $f['product'], 'quantity' => $qty, 'unit_cost' => 500]],
            ]);
        case 'add purchase line':
            [$purchase] = qtyPurchaseLine($test, $f);

            return $test->postJson("/api/v1/purchases/{$purchase}/items", [
                'product_id' => $f['product'], 'quantity' => $qty, 'unit_cost' => 500, 'reason' => 'test',
            ]);
        case 'edit purchase line':
            [$purchase, $line] = qtyPurchaseLine($test, $f);

            return $test->patchJson("/api/v1/purchases/{$purchase}/items/{$line}", ['quantity' => $qty, 'reason' => 'test']);
        case 'purchase correction allocations':
            [$purchase, $line] = qtyPurchaseLine($test, $f, $qty);

            return $test->deleteJson("/api/v1/purchases/{$purchase}/items/{$line}", [
                'reason' => 'test', 'allocations' => [['location_id' => $f['shop'], 'quantity' => $qty]],
            ]);
        case 'delete purchase allocations':
            [$purchase] = qtyPurchaseLine($test, $f, $qty);

            return $test->deleteJson("/api/v1/purchases/{$purchase}", [
                'reason' => 'test', 'allocations' => [$f['product'] => [['location_id' => $f['shop'], 'quantity' => $qty]]],
            ]);
        case 'create distribution':
            return $test->postJson('/api/v1/distributions', [
                'from_location_id' => $f['store'], 'to_location_id' => $f['shop'], 'distributed_at' => now()->toIso8601String(),
                'items' => [['product_id' => $f['product'], 'quantity_sent' => $qty]],
            ]);
        case 'confirm distribution':
            [$distribution, $item] = qtyDistributionItem($f);
            Sanctum::actingAs($f['seller']);
            DB::statement("SELECT set_config('app.role', 'seller', false)");
            DB::statement("SELECT set_config('app.location_ids', '".json_encode([$f['shop']])."', false)");
            try {
                return $test->postJson("/api/v1/distributions/{$distribution}/confirm", [
                    'items' => [['distribution_item_id' => $item, 'quantity_received' => $qty]],
                ]);
            } finally {
                DB::unprepared('RESET app.role');
                DB::unprepared('RESET app.location_ids');
            }
        case 'stock adjust':
            return $test->postJson('/api/v1/stock/adjust', [
                'product_id' => $f['product'], 'location_id' => $f['shop'], 'new_quantity' => $qty,
            ]);
        case 'sale':
            return $test->postJson('/api/v1/sales', [
                'payment_method' => 'nmb', 'sale_date' => today()->toDateString(), 'location_id' => $f['shop'],
                'items' => [['product_id' => $f['product'], 'quantity' => $qty]],
            ]);
        case 'saloon sale':
            return $test->postJson('/api/v1/saloon-sales', [
                'location_id' => $f['shop'], 'provider_id' => $f['provider'], 'saloon_service_id' => $f['service'],
                'product_id' => $f['product'], 'product_quantity' => $qty, 'amount' => 15000, 'sale_date' => today()->toDateString(),
            ]);
    }
    throw new InvalidArgumentException($endpoint);
}

it('refuses 1.5 of a piece product on every endpoint', function (string $endpoint) {
    $f = qtyFixtures('piece');

    $response = qtyCall($this, $endpoint, $f, '1.5');

    $field = str_replace('{product}', (string) $f['product'], QTY_FIELD[$endpoint]);
    $response->assertStatus(422)->assertJsonValidationErrors($field);
    expect($response->json('errors')[$field][0])->toContain('whole numbers only');
})->with(QTY_ENDPOINTS);

it('accepts 0.125 of a kg product on every endpoint', function (string $endpoint) {
    $f = qtyFixtures('kg');

    $response = qtyCall($this, $endpoint, $f, '0.125');
    expect($response->status())->toBeIn([200, 201]);

    // The endpoints must STORE the decimal, not just accept it.
    DB::statement("SELECT set_config('app.role', 'admin', false)");
    $correction = fn (int $location) => DB::table('stock_movements')->where('movement_type', 'purchase_correction')
        ->where('reference_type', 'purchase')->where('reference_id', qtyLastPurchase()[0] ?? 0)->where('location_id', $location)->sum('quantity');
    if ($endpoint === 'create purchase') {
        $id = $response->json('data.id');
        expect(DB::table('purchase_items')->where('purchase_id', $id)->value('quantity'))->toBe('0.125')
            ->and(DB::table('stock_movements')->where('reference_type', 'purchase')->where('reference_id', $id)->value('quantity'))->toBe('0.125');
    }
    if ($endpoint === 'add purchase line') {
        [$purchase] = qtyLastPurchase();
        expect(DB::table('purchase_items')->where('purchase_id', $purchase)->where('id', $response->json('data.id'))->value('quantity'))->toBe('0.125')
            ->and(DB::table('stock_movements')->where('reference_type', 'purchase')->where('reference_id', $purchase)->where('movement_type', 'purchase')->orderByDesc('id')->value('quantity'))->toBe('0.125');
    }
    if ($endpoint === 'edit purchase line') {
        [$purchase, $line] = qtyLastPurchase();
        expect(DB::table('purchase_items')->where('id', $line)->value('quantity'))->toBe('0.125')
            ->and((string) $correction($f['store']))->toBe('-4.875');
    }
    if (in_array($endpoint, ['purchase correction allocations', 'delete purchase allocations'], true)) {
        expect((string) $correction($f['shop']))->toBe('-0.125')
            ->and((string) $correction($f['store']))->toBe('-4.875');
    }
    if ($endpoint === 'create distribution') {
        $id = $response->json('data.id');
        expect(DB::table('distribution_items')->where('distribution_id', $id)->value('quantity_sent'))->toBe('0.125')
            ->and(DB::table('stock_movements')->where('reference_type', 'distribution')->where('reference_id', $id)->value('quantity'))->toBe('-0.125');
    }
    if ($endpoint === 'confirm distribution') {
        $id = $response->json('data.id');
        expect(DB::table('distribution_items')->where('distribution_id', $id)->value('quantity_received'))->toBe('0.125')
            ->and(DB::table('stock_movements')->where('reference_type', 'distribution')->where('reference_id', $id)->where('movement_type', 'distribution_in')->value('quantity'))->toBe('0.125');
    }
    if ($endpoint === 'stock adjust') {
        // The shop held 50; the adjustment to 0.125 is the exact delta.
        expect(DB::table('stock_movements')->where('movement_type', 'adjustment')->where('location_id', $f['shop'])->value('quantity'))->toBe('-49.875')
            ->and((string) DB::table('v_current_stock')->where('product_id', $f['product'])->where('location_id', $f['shop'])->value('current_stock'))->toBe('0.125');
    }
    if ($endpoint === 'sale') {
        $id = $response->json('data.id');
        expect(DB::table('sale_items')->where('sale_id', $id)->value('quantity'))->toBe('0.125')
            ->and(DB::table('stock_movements')->where('reference_type', 'sale')->where('reference_id', $id)->value('quantity'))->toBe('-0.125');
    }
    if ($endpoint === 'saloon sale') {
        expect(DB::table('saloon_sales')->where('id', $response->json('data.id'))->value('product_quantity'))->toBe('0.125');
    }
    DB::unprepared('RESET app.role');
})->with(QTY_ENDPOINTS);
