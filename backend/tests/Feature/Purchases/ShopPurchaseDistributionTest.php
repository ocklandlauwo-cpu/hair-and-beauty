<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * With the distribution module, a purchase an admin or store keeper receives into a shop is
 * recorded into the store and sent on as a pending distribution the shop's seller confirms.
 * A seller's purchase into their own shop, and businesses without the module, stay direct.
 */

function spdFixtures(): array
{
    $now = now();
    $shopA = DB::table('locations')->insertGetId(['name' => 'SPDShopA'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $shopB = DB::table('locations')->insertGetId(['name' => 'SPDShopB'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $cat = DB::table('categories')->insertGetId(['name' => 'SPDCat'.uniqid(), 'created_at' => $now, 'updated_at' => $now]);
    $prod = DB::table('products')->insertGetId(['category_id' => $cat, 'name' => 'SPDProd'.uniqid(), 'wholesale_price' => 100, 'retail_price' => 150, 'created_at' => $now, 'updated_at' => $now]);
    $store = (int) DB::table('locations')->where('type', 'store')->orderBy('id')->value('id');
    $admin = User::factory()->admin()->create();

    return compact('shopA', 'shopB', 'prod', 'store', 'admin');
}

function spdBody(array $f, array $extra = [], int $qty = 10): array
{
    return array_merge([
        'purchase_date' => today('Africa/Dar_es_Salaam')->toDateString(),
        'items' => [['product_id' => $f['prod'], 'quantity' => $qty, 'unit_cost' => 50]],
    ], $extra);
}

function spdStock(int $productId, int $locationId): int
{
    return (int) DB::table('stock_movements')->where('product_id', $productId)->where('location_id', $locationId)->sum('quantity');
}

function spdSetRoles(?array $roles): void
{
    Business::whereKey(1)->update(['settings' => $roles === null ? [] : ['direct_purchase_roles' => $roles]]);
}

/** A Starter business without the distribution module: a store, a shop, a product, an admin. */
function spdStarter(): array
{
    $b = Business::create([
        'name' => 'SPD Starter', 'slug' => 'spd-'.uniqid(), 'industry' => 'retail', 'owner_name' => 'O', 'is_active' => true,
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

function spdLinked(int $purchaseId): ?object
{
    return DB::table('distributions')->where('purchase_id', $purchaseId)->first();
}

test('an admin purchase into a shop becomes a pending distribution from the store', function () {
    $f = spdFixtures();
    Sanctum::actingAs($f['admin']);
    $storeBefore = spdStock($f['prod'], $f['store']);

    $res = $this->postJson('/api/v1/purchases', spdBody($f, ['location_id' => $f['shopA'], 'supplier_name' => 'Kariakoo Wholesale']))
        ->assertCreated()
        ->assertJsonPath('data.location_id', $f['store'])
        ->assertJsonPath('data.shop_location_id', $f['shopA'])
        ->assertJsonPath('data.pending_distribution', true)
        ->json('data');

    $d = spdLinked($res['id']);
    expect($d)->not->toBeNull()
        ->and((int) $res['distribution_id'])->toBe((int) $d->id)
        ->and($d->status)->toBe('pending')
        ->and((int) $d->from_location_id)->toBe($f['store'])
        ->and((int) $d->to_location_id)->toBe($f['shopA'])
        ->and((int) $d->distributed_by)->toBe($f['admin']->id)
        ->and($d->notes)->toContain('Purchase #'.$res['id']);

    $items = DB::table('distribution_items')->where('distribution_id', $d->id)->get();
    expect($items)->toHaveCount(1)
        ->and((int) $items[0]->product_id)->toBe($f['prod'])
        ->and((int) $items[0]->quantity_sent)->toBe(10);

    // Into the store and straight out on the distribution: the store's total is unchanged, the shop has nothing yet.
    expect(spdStock($f['prod'], $f['store']))->toBe($storeBefore)
        ->and(spdStock($f['prod'], $f['shopA']))->toBe(0)
        ->and((int) DB::table('stock_movements')->where('reference_type', 'purchase')->where('reference_id', $res['id'])->value('location_id'))->toBe($f['store'])
        ->and((float) DB::table('products')->where('id', $f['prod'])->value('latest_cost'))->toBe(50.0);
});

test('the shop seller confirms it and the stock lands in the shop', function () {
    $f = spdFixtures();
    Sanctum::actingAs($f['admin']);
    $id = $this->postJson('/api/v1/purchases', spdBody($f, ['location_id' => $f['shopA']], 7))->assertCreated()->json('data.id');
    $d = spdLinked($id);
    $item = DB::table('distribution_items')->where('distribution_id', $d->id)->value('id');

    Sanctum::actingAs(User::factory()->seller()->create(['location_id' => $f['shopA']]));
    $this->postJson("/api/v1/distributions/{$d->id}/confirm", ['items' => [['distribution_item_id' => $item, 'quantity_received' => 7]]])
        ->assertOk();

    expect(DB::table('distributions')->where('id', $d->id)->value('status'))->toBe('confirmed')
        ->and(spdStock($f['prod'], $f['shopA']))->toBe(7);
});

test('a store keeper purchase into a shop is also pending, with its batch carried on', function () {
    $f = spdFixtures();
    spdSetRoles(null);
    Sanctum::actingAs(User::factory()->storeKeeper()->create());
    $expiry = now()->addMonths(6)->toDateString();

    $id = $this->postJson('/api/v1/purchases', spdBody($f, [
        'location_id' => $f['shopB'],
        'items' => [['product_id' => $f['prod'], 'quantity' => 4, 'unit_cost' => 50, 'batch_number' => 'SPD-1', 'expiry_date' => $expiry]],
    ]))->assertCreated()->assertJsonPath('data.pending_distribution', true)->json('data.id');

    $batch = DB::table('batches')->where('product_id', $f['prod'])->where('batch_number', 'SPD-1')->value('id');
    $d = spdLinked($id);
    expect($d->status)->toBe('pending')
        ->and((int) DB::table('distribution_items')->where('distribution_id', $d->id)->value('batch_id'))->toBe((int) $batch)
        ->and(spdStock($f['prod'], $f['shopB']))->toBe(0);
});

test('a seller purchase into their own shop still goes straight in', function () {
    $f = spdFixtures();
    spdSetRoles(['admin', 'seller']);
    Sanctum::actingAs(User::factory()->seller()->create(['location_id' => $f['shopA']]));

    $this->postJson('/api/v1/purchases', spdBody($f, ['location_id' => $f['shopA']], 3))
        ->assertCreated()
        ->assertJsonPath('data.location_id', $f['shopA'])
        ->assertJsonPath('data.pending_distribution', false)
        ->assertJsonPath('data.distribution_id', null);

    expect(spdStock($f['prod'], $f['shopA']))->toBe(3);
});

test('a purchase into the store creates no distribution', function () {
    $f = spdFixtures();
    Sanctum::actingAs($f['admin']);

    $id = $this->postJson('/api/v1/purchases', spdBody($f, ['location_id' => $f['store']]))
        ->assertCreated()->assertJsonPath('data.pending_distribution', false)->json('data.id');

    expect(DB::table('distributions')->where('purchase_id', $id)->exists())->toBeFalse();
});

test('without the distribution module a shop purchase still goes straight in', function () {
    $f = spdStarter();
    Sanctum::actingAs($f['admin']);

    $this->postJson('/api/v1/purchases', spdBody($f, ['location_id' => $f['shop']]))
        ->assertCreated()
        ->assertJsonPath('data.location_id', $f['shop'])
        ->assertJsonPath('data.pending_distribution', false);
});

test('corrections wait while the purchase distribution is pending, and work once confirmed', function () {
    $f = spdFixtures();
    Sanctum::actingAs($f['admin']);
    $p = $this->postJson('/api/v1/purchases', spdBody($f, ['location_id' => $f['shopA']]))->assertCreated()->json('data.id');
    $item = DB::table('purchase_items')->where('purchase_id', $p)->value('id');
    $d = spdLinked($p);

    $this->patchJson("/api/v1/purchases/{$p}/items/{$item}", ['quantity' => 12, 'reason' => 'Recount'])
        ->assertStatus(422)->assertJsonPath('code', 'purchase_distribution_pending')
        ->assertJsonPath('distribution_id', (int) $d->id);
    $this->deleteJson("/api/v1/purchases/{$p}", ['reason' => 'Wrong'])
        ->assertStatus(422)->assertJsonPath('code', 'purchase_distribution_pending');
    expect((int) DB::table('purchase_items')->where('id', $item)->value('quantity'))->toBe(10);

    $distItem = DB::table('distribution_items')->where('distribution_id', $d->id)->value('id');
    Sanctum::actingAs(User::factory()->seller()->create(['location_id' => $f['shopA']]));
    $this->postJson("/api/v1/distributions/{$d->id}/confirm", ['items' => [['distribution_item_id' => $distItem, 'quantity_received' => 10]]])->assertOk();

    Sanctum::actingAs($f['admin']);
    $this->patchJson("/api/v1/purchases/{$p}/items/{$item}", ['quantity' => 12, 'reason' => 'Recount'])->assertOk();
});
