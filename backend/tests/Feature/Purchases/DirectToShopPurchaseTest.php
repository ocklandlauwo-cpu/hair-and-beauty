<?php

use App\Http\Controllers\Api\V1\PurchaseController;
use App\Http\Requests\Api\V1\StorePurchaseRequest;
use App\Models\Business;
use App\Models\Plan;
use App\Models\PurchaseItem;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

/*
 * Purchases received directly into a shop (POST /purchases location_id), who may do it
 * (business setting direct_purchase_roles), corrections of such purchases, and the
 * business settings endpoint.
 */

/** Business 1 (all modules): two shops, a product and an admin. */
function dtsFixtures(): array
{
    $now = now();
    $shopA = DB::table('locations')->insertGetId(['name' => 'DTSShopA'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $shopB = DB::table('locations')->insertGetId(['name' => 'DTSShopB'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $closed = DB::table('locations')->insertGetId(['name' => 'DTSClosed'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => false, 'created_at' => $now, 'updated_at' => $now]);
    $cat = DB::table('categories')->insertGetId(['name' => 'DTSCat'.uniqid(), 'created_at' => $now, 'updated_at' => $now]);
    $prod = DB::table('products')->insertGetId(['category_id' => $cat, 'name' => 'DTSProd'.uniqid(), 'wholesale_price' => 100, 'retail_price' => 150, 'created_at' => $now, 'updated_at' => $now]);
    $store = (int) DB::table('locations')->where('type', 'store')->orderBy('id')->value('id');
    $admin = User::factory()->admin()->create();

    return compact('shopA', 'shopB', 'closed', 'prod', 'store', 'admin');
}

function dtsBody(array $f, array $extra = [], int $qty = 10): array
{
    return array_merge([
        'purchase_date' => today('Africa/Dar_es_Salaam')->toDateString(),
        'items' => [['product_id' => $f['prod'], 'quantity' => $qty, 'unit_cost' => 50]],
    ], $extra);
}

function dtsStock(int $productId, int $locationId): int
{
    return (int) DB::table('stock_movements')->where('product_id', $productId)->where('location_id', $locationId)->sum('quantity');
}

function dtsSetRoles(?array $roles): void
{
    Business::whereKey(1)->update(['settings' => $roles === null ? [] : ['direct_purchase_roles' => $roles]]);
}

// ── Receiving into a shop ───────────────────────────────────────────────────

test('an admin purchase into a shop goes through the store as a pending distribution', function () {
    $f = dtsFixtures();
    Sanctum::actingAs($f['admin']);
    $storeBefore = dtsStock($f['prod'], $f['store']);

    $id = $this->postJson('/api/v1/purchases', dtsBody($f, ['location_id' => $f['shopA']]))
        ->assertCreated()->assertJsonPath('data.location_id', $f['store'])
        ->assertJsonPath('data.shop_location_id', $f['shopA'])->json('data.id');

    $moves = DB::table('stock_movements')->where('reference_type', 'purchase')->where('reference_id', $id)->get();
    expect($moves)->toHaveCount(1)
        ->and((int) $moves[0]->location_id)->toBe($f['store'])
        ->and($moves[0]->movement_type)->toBe('purchase')
        ->and(dtsStock($f['prod'], $f['shopA']))->toBe(0)
        ->and(dtsStock($f['prod'], $f['store']))->toBe($storeBefore)
        ->and(DB::table('distributions')->where('purchase_id', $id)->value('status'))->toBe('pending')
        ->and((float) DB::table('products')->where('id', $f['prod'])->value('latest_cost'))->toBe(50.0);
});

test('without location_id the purchase goes to the store when distribution is on', function () {
    $f = dtsFixtures();
    Sanctum::actingAs($f['admin']);

    $id = $this->postJson('/api/v1/purchases', dtsBody($f))->assertCreated()->assertJsonPath('data.location_id', $f['store'])->json('data.id');

    expect((int) DB::table('stock_movements')->where('reference_type', 'purchase')->where('reference_id', $id)->value('location_id'))->toBe($f['store']);
});

test('an inactive shop, an unknown location or another business location is refused', function () {
    $f = dtsFixtures();
    $other = Business::create(['name' => 'DTS Other', 'slug' => 'dts-other-'.uniqid(), 'owner_name' => 'Owner', 'industry' => 'retail']);
    $otherShop = BusinessContext::run($other, fn () => DB::table('locations')->insertGetId(['name' => 'Theirs', 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]));
    Sanctum::actingAs($f['admin']);

    foreach ([$f['closed'], 999999999, $otherShop, 'abc'] as $loc) {
        $this->postJson('/api/v1/purchases', dtsBody($f, ['location_id' => $loc]))
            ->assertStatus(422)->assertJsonValidationErrors('location_id');
    }
    expect(DB::table('stock_movements')->where('product_id', $f['prod'])->count())->toBe(0);
});

test('a store keeper receives into a shop with the default setting', function () {
    $f = dtsFixtures();
    dtsSetRoles(null);
    Sanctum::actingAs(User::factory()->storeKeeper()->create());

    $id = $this->postJson('/api/v1/purchases', dtsBody($f, ['location_id' => $f['shopB']]))->assertCreated()->json('data.id');
    // Sent on as a pending distribution: the shop gets it when its seller confirms.
    expect(dtsStock($f['prod'], $f['shopB']))->toBe(0)
        ->and((int) DB::table('distributions')->where('purchase_id', $id)->value('to_location_id'))->toBe($f['shopB']);
});

test('a store keeper not in the setting may still receive into the store but not a shop', function () {
    $f = dtsFixtures();
    dtsSetRoles(['admin']);
    Sanctum::actingAs(User::factory()->storeKeeper()->create());

    $this->postJson('/api/v1/purchases', dtsBody($f, ['location_id' => $f['shopB']]))->assertForbidden();
    $this->postJson('/api/v1/purchases', dtsBody($f, ['location_id' => $f['store']]))->assertCreated();
    expect(dtsStock($f['prod'], $f['shopB']))->toBe(0);
});

// ── Sellers ─────────────────────────────────────────────────────────────────

test('a seller with the setting receives into their own shop', function () {
    $f = dtsFixtures();
    dtsSetRoles(['admin', 'seller']);
    $seller = User::factory()->seller()->create(['location_id' => $f['shopA']]);
    Sanctum::actingAs($seller);

    $id = $this->postJson('/api/v1/purchases', dtsBody($f, ['location_id' => $f['shopA'], 'supplier_name' => 'Local'], 4))
        ->assertCreated()->json('data.id');

    expect(dtsStock($f['prod'], $f['shopA']))->toBe(4);
    $purchase = DB::table('purchases')->where('id', $id)->first();
    expect((int) $purchase->purchased_by)->toBe($seller->id)
        ->and((int) $purchase->business_id)->toBe(1)
        ->and((int) DB::table('stock_movements')->where('reference_type', 'purchase')->where('reference_id', $id)->value('performed_by'))->toBe($seller->id);

    // The seller's own request context is restored: they still cannot read purchases.
    $this->getJson('/api/v1/purchases')->assertForbidden();
});

test('a seller with the setting is refused another shop and the store', function () {
    $f = dtsFixtures();
    dtsSetRoles(['admin', 'seller']);
    Sanctum::actingAs(User::factory()->seller()->create(['location_id' => $f['shopA']]));

    $this->postJson('/api/v1/purchases', dtsBody($f, ['location_id' => $f['shopB']]))->assertForbidden();
    $this->postJson('/api/v1/purchases', dtsBody($f, ['location_id' => $f['store']]))->assertForbidden();
    $this->postJson('/api/v1/purchases', dtsBody($f))->assertForbidden(); // defaults to the store
    expect(DB::table('stock_movements')->where('product_id', $f['prod'])->count())->toBe(0)
        ->and(DB::table('purchases')->where('purchased_by', auth()->id())->count())->toBe(0);
});

test('a seller without the setting is refused', function () {
    $f = dtsFixtures();
    dtsSetRoles(null);
    Sanctum::actingAs(User::factory()->seller()->create(['location_id' => $f['shopA']]));

    $this->postJson('/api/v1/purchases', dtsBody($f, ['location_id' => $f['shopA']]))->assertForbidden();
    expect(dtsStock($f['prod'], $f['shopA']))->toBe(0);
});

// ── Without the distribution module ─────────────────────────────────────────

function dtsStarter(): array
{
    $b = Business::create([
        'name' => 'DTS Starter', 'slug' => 'dts-'.uniqid(), 'industry' => 'retail', 'owner_name' => 'O', 'is_active' => true,
        'modules' => [], 'plan_id' => Plan::where('code', 'starter')->value('id'),
        'trial_ends_at' => now()->addDays(20)->toDateString(),
    ])->refresh();
    $ids = BusinessContext::run($b, function () {
        $now = now();
        $store = DB::table('locations')->insertGetId(['name' => 'S Store', 'type' => 'store', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $shop = DB::table('locations')->insertGetId(['name' => 'S Shop', 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $cat = DB::table('categories')->insertGetId(['name' => 'S Cat', 'created_at' => $now, 'updated_at' => $now]);
        $prod = DB::table('products')->insertGetId(['category_id' => $cat, 'name' => 'S Prod', 'wholesale_price' => 100, 'retail_price' => 150, 'created_at' => $now, 'updated_at' => $now]);

        return compact('store', 'shop', 'prod');
    });

    return $ids + ['business' => $b, 'admin' => User::factory()->admin()->create(['business_id' => $b->id])];
}

test('without distribution the store is refused and location_id is required', function () {
    $f = dtsStarter();
    Sanctum::actingAs($f['admin']);

    $this->postJson('/api/v1/purchases', dtsBody($f, ['location_id' => $f['store']]))
        ->assertForbidden()->assertJson(['code' => 'module_disabled', 'module' => 'distribution']);
    $this->postJson('/api/v1/purchases', dtsBody($f))->assertStatus(422)->assertJsonValidationErrors('location_id');

    $this->postJson('/api/v1/purchases', dtsBody($f, ['location_id' => $f['shop']]))->assertCreated();
    expect(BusinessContext::run($f['business'], fn () => dtsStock($f['prod'], $f['shop'])))->toBe(10)
        ->and(BusinessContext::run($f['business'], fn () => dtsStock($f['prod'], $f['store'])))->toBe(0);
});

// ── Corrections of a direct-to-shop purchase ────────────────────────────────

/** A purchase straight into shop A (a seller's own shop purchase), then acting as the admin again. */
function dtsDirectShopPurchase($test, array $f): int
{
    dtsSetRoles(['admin', 'seller']);
    Sanctum::actingAs(User::factory()->seller()->create(['location_id' => $f['shopA']]));
    $id = $test->postJson('/api/v1/purchases', dtsBody($f, ['location_id' => $f['shopA']]))
        ->assertCreated()->assertJsonPath('data.location_id', $f['shopA'])->json('data.id');
    Sanctum::actingAs($f['admin']);

    return $id;
}

test('a correction of a shop purchase reduces from that shop first', function () {
    $f = dtsFixtures();
    $p = dtsDirectShopPurchase($this, $f);
    // shop A 10, shop B 3 (moved by an adjustment), store untouched
    DB::table('stock_movements')->insert(['product_id' => $f['prod'], 'location_id' => $f['shopA'], 'movement_type' => 'adjustment', 'quantity' => -3, 'reference_type' => 'test', 'reference_id' => 0, 'unit_cost' => 0, 'performed_by' => $f['admin']->id, 'created_at' => now()]);
    DB::table('stock_movements')->insert(['product_id' => $f['prod'], 'location_id' => $f['shopB'], 'movement_type' => 'adjustment', 'quantity' => 3, 'reference_type' => 'test', 'reference_id' => 0, 'unit_cost' => 0, 'performed_by' => $f['admin']->id, 'created_at' => now()]);
    $item = DB::table('purchase_items')->where('purchase_id', $p)->value('id');

    $avail = $this->getJson("/api/v1/purchases/{$p}/items/{$item}/availability?remove=9")->assertOk()->json('data');
    expect($avail['store'])->toMatchArray(['location_id' => $f['shopA'], 'stock' => '7.000'])
        ->and(collect($avail['shops'])->pluck('location_id')->all())->not->toContain($f['shopA'])
        ->and(collect($avail['shops'])->firstWhere('location_id', $f['shopB'])['stock'])->toBe('3.000');

    // The receiving shop cannot also be named in the allocations.
    $this->patchJson("/api/v1/purchases/{$p}/items/{$item}", [
        'quantity' => 1, 'reason' => 'Typo', 'allocations' => [['location_id' => $f['shopA'], 'quantity' => 2]],
    ])->assertStatus(422)->assertJsonPath('code', 'allocation_mismatch');

    $this->patchJson("/api/v1/purchases/{$p}/items/{$item}", [
        'quantity' => 1, 'reason' => 'Typo', 'allocations' => [['location_id' => $f['shopB'], 'quantity' => 2]],
    ])->assertOk();

    expect(dtsStock($f['prod'], $f['shopA']))->toBe(0)
        ->and(dtsStock($f['prod'], $f['shopB']))->toBe(1);
    $rows = DB::table('stock_movements')->where('movement_type', 'purchase_correction')->where('reference_id', $p)->orderBy('id')->get();
    expect($rows->map(fn ($r) => [(int) $r->location_id, (int) $r->quantity])->all())->toBe([[$f['shopA'], -7], [$f['shopB'], -2]]);
});

test('increasing and adding a line on a shop purchase write to that shop', function () {
    $f = dtsFixtures();
    $storeBefore = dtsStock($f['prod'], $f['store']);
    $p = dtsDirectShopPurchase($this, $f);
    $item = DB::table('purchase_items')->where('purchase_id', $p)->value('id');

    $this->patchJson("/api/v1/purchases/{$p}/items/{$item}", ['quantity' => 12, 'reason' => 'Recount'])->assertOk();
    $this->postJson("/api/v1/purchases/{$p}/items", [
        'product_id' => $f['prod'], 'quantity' => 5, 'unit_cost' => 40, 'reason' => 'Forgot a line',
    ])->assertCreated();

    expect(dtsStock($f['prod'], $f['shopA']))->toBe(17)
        ->and(dtsStock($f['prod'], $f['store']))->toBe($storeBefore);
    $added = DB::table('stock_movements')->where('movement_type', 'purchase')->where('reference_id', $p)->orderBy('id')->get();
    expect($added->pluck('location_id')->map(fn ($v) => (int) $v)->all())->toBe([$f['shopA'], $f['shopA']]);
});

// ── Business settings ───────────────────────────────────────────────────────

test('an admin sets direct_purchase_roles', function () {
    $f = dtsFixtures();
    Sanctum::actingAs($f['admin']);

    $this->putJson('/api/v1/business/settings', ['direct_purchase_roles' => ['seller', 'admin']])
        ->assertOk()
        ->assertJsonPath('data.settings.direct_purchase_roles', ['admin', 'seller'])
        ->assertJsonPath('data.entitlements.direct_purchase_roles', ['admin', 'seller']);

    $settings = Business::find(1)->settings;
    expect($settings['direct_purchase_roles'])->toBe(['admin', 'seller']);
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.business.entitlements.direct_purchase_roles', ['admin', 'seller']);
});

test('the settings endpoint keeps other settings keys', function () {
    $f = dtsFixtures();
    Business::whereKey(1)->update(['settings' => ['other_key' => 5]]);
    Sanctum::actingAs($f['admin']);

    $this->putJson('/api/v1/business/settings', ['direct_purchase_roles' => ['admin']])->assertOk();
    expect(Business::find(1)->settings)->toEqual(['other_key' => 5, 'direct_purchase_roles' => ['admin']]);
});

test('the settings endpoint validates the roles', function (mixed $roles) {
    $f = dtsFixtures();
    Sanctum::actingAs($f['admin']);

    $errors = $this->putJson('/api/v1/business/settings', ['direct_purchase_roles' => $roles])
        ->assertStatus(422)->json('errors');

    expect($errors)->not->toBeEmpty()
        ->and(array_keys($errors))->each->toStartWith('direct_purchase_roles');
})->with([
    'missing admin' => [['store_keeper', 'seller']],
    'empty' => [[]],
    'not an array' => ['admin'],
    'unknown role' => [['admin', 'manager']],
    'duplicate' => [['admin', 'admin']],
    'super admin' => [['admin', 'super_admin']],
]);

test('only an admin may change settings', function () {
    $f = dtsFixtures();
    foreach ([User::factory()->storeKeeper()->create(), User::factory()->seller()->create(['location_id' => $f['shopA']])] as $user) {
        Sanctum::actingAs($user);
        $this->putJson('/api/v1/business/settings', ['direct_purchase_roles' => ['admin', 'seller']])->assertForbidden();
    }
    expect(Business::find(1)->settings['direct_purchase_roles'] ?? null)->not->toBe(['admin', 'seller']);
});

test('a read-only business cannot change settings', function () {
    $f = dtsStarter();
    Business::whereKey($f['business']->id)->update(['trial_ends_at' => now('Africa/Dar_es_Salaam')->subDays(8)->toDateString()]);
    Sanctum::actingAs($f['admin']);

    $this->putJson('/api/v1/business/settings', ['direct_purchase_roles' => ['admin']])
        ->assertForbidden()->assertJsonPath('code', 'subscription_read_only');
});

// ── Review fixes ────────────────────────────────────────────────────────────

test('a batch_id of another product is refused on that item', function () {
    $f = dtsFixtures();
    $cat = DB::table('products')->where('id', $f['prod'])->value('category_id');
    $other = DB::table('products')->insertGetId(['category_id' => $cat, 'name' => 'DTSOther'.uniqid(), 'wholesale_price' => 100, 'retail_price' => 150, 'created_at' => now(), 'updated_at' => now()]);
    $foreignBatch = DB::table('batches')->insertGetId(['product_id' => $other, 'batch_number' => 'DTS-X', 'created_at' => now(), 'updated_at' => now()]);
    $ownBatch = DB::table('batches')->insertGetId(['product_id' => $f['prod'], 'batch_number' => 'DTS-O', 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($f['admin']);

    $this->postJson('/api/v1/purchases', dtsBody($f, [
        'location_id' => $f['shopA'],
        'items' => [
            ['product_id' => $f['prod'], 'quantity' => 1, 'unit_cost' => 50, 'batch_id' => $ownBatch],
            ['product_id' => $f['prod'], 'quantity' => 1, 'unit_cost' => 50, 'batch_id' => $foreignBatch],
        ],
    ]))->assertStatus(422)->assertJsonValidationErrors('items.1.batch_id')->assertJsonMissingValidationErrors('items.0.batch_id');
    expect(dtsStock($f['prod'], $f['shopA']))->toBe(0);

    $id = $this->postJson('/api/v1/purchases', dtsBody($f, [
        'location_id' => $f['shopA'],
        'items' => [['product_id' => $f['prod'], 'quantity' => 2, 'unit_cost' => 50, 'batch_id' => $ownBatch]],
    ]))->assertCreated()->json('data.id');
    // The admin's shop purchase is sent on as a pending distribution carrying the batch.
    $distribution = DB::table('distributions')->where('purchase_id', $id)->value('id');
    expect(DB::table('distribution_items')->where('distribution_id', $distribution)->where('batch_id', $ownBatch)->sum('quantity_sent'))->toBe('2.000');
});

/**
 * A test-only route that runs PurchaseController@store and then reports the DB session context
 * while still inside the request (SetDbSessionContext restores the test's own context afterwards).
 */
function dtsContextRoute(): string
{
    Route::post('/api/v1/_test/dts-purchase', function (StorePurchaseRequest $request) {
        $error = null;
        try {
            $status = app(PurchaseController::class)->store($request)->getStatusCode();
        } catch (RuntimeException $e) {
            $status = null;
            $error = $e->getMessage();
        }
        $ctx = DB::selectOne("SELECT current_setting('app.role', true) AS role, current_setting('app.location_ids', true) AS location_ids, current_setting('app.business_id', true) AS business_id");

        return response()->json(['status' => $status, 'error' => $error, 'role' => $ctx->role, 'location_ids' => $ctx->location_ids, 'business_id' => $ctx->business_id]);
    })->middleware(['api', 'auth:sanctum', 'business-access']);

    return '/api/v1/_test/dts-purchase';
}

test('a seller receives a batch into their own shop and their context is restored', function () {
    $f = dtsFixtures();
    dtsSetRoles(['admin', 'seller']);
    Sanctum::actingAs(User::factory()->seller()->create(['location_id' => $f['shopA']]));
    $expiry = now()->addMonths(6)->toDateString();

    $res = $this->postJson(dtsContextRoute(), dtsBody($f, [
        'location_id' => $f['shopA'],
        'items' => [['product_id' => $f['prod'], 'quantity' => 3, 'unit_cost' => 50, 'batch_number' => 'DTS-SELLER', 'expiry_date' => $expiry]],
    ]))->assertOk()->json();

    expect($res['status'])->toBe(201)
        ->and($res['role'])->toBe('seller')
        ->and($res['location_ids'])->toBe(json_encode([$f['shopA']]))
        ->and($res['business_id'])->toBe('1');
    $batch = DB::table('batches')->where('product_id', $f['prod'])->where('batch_number', 'DTS-SELLER')->first();
    expect($batch)->not->toBeNull()
        ->and((string) $batch->expiry_date)->toStartWith($expiry)
        ->and((int) DB::table('stock_movements')->where('batch_id', $batch->id)->where('location_id', $f['shopA'])->sum('quantity'))->toBe(3);
});

test('a failure inside the elevated write rolls back and restores the seller context', function () {
    $f = dtsFixtures();
    dtsSetRoles(['admin', 'seller']);
    Sanctum::actingAs(User::factory()->seller()->create(['location_id' => $f['shopA']]));
    PurchaseItem::creating(function () {
        throw new RuntimeException('forced failure');
    });

    $res = $this->postJson(dtsContextRoute(), dtsBody($f, ['location_id' => $f['shopA']]))->assertOk()->json();

    expect($res['error'])->toBe('forced failure')
        ->and($res['role'])->toBe('seller')
        ->and($res['location_ids'])->toBe(json_encode([$f['shopA']]))
        ->and($res['business_id'])->toBe('1')
        ->and(dtsStock($f['prod'], $f['shopA']))->toBe(0)
        ->and(DB::table('purchases')->where('purchased_by', auth()->id())->count())->toBe(0);
});
