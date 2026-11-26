<?php

use App\Models\Business;
use App\Support\BusinessContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function otherBusiness(): Business
{
    return Business::create(['name' => 'Other Biz', 'slug' => 'other-'.uniqid(), 'industry' => 'retail']);
}

/**
 * Insert a location, category, product, user, sale and a stock movement
 * for whatever business is currently in context.
 */
function seedTenantFixtures(): array
{
    $now = now();
    $locId = DB::table('locations')->insertGetId(['name' => 'TLoc'.uniqid(), 'type' => 'store', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $catId = DB::table('categories')->insertGetId(['name' => 'TCat'.uniqid(), 'created_at' => $now, 'updated_at' => $now]);
    $prodId = DB::table('products')->insertGetId(['category_id' => $catId, 'name' => 'TProd'.uniqid(), 'wholesale_price' => 100, 'retail_price' => 150, 'created_at' => $now, 'updated_at' => $now]);
    $userId = DB::table('users')->insertGetId(['name' => 'TUser', 'email' => uniqid().'@t.com', 'password' => bcrypt('x'), 'role' => 'admin', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $saleId = DB::table('sales')->insertGetId(['location_id' => $locId, 'sold_by' => $userId, 'payment_method' => 'nmb', 'total_amount' => 100, 'discount_amount' => 0, 'sale_date' => today(), 'created_at' => $now, 'updated_at' => $now]);
    DB::table('stock_movements')->insert([
        'product_id' => $prodId, 'location_id' => $locId, 'movement_type' => 'purchase', 'quantity' => 10,
        'reference_type' => 'purchase', 'reference_id' => 1, 'unit_cost' => 50, 'performed_by' => $userId, 'created_at' => $now,
    ]);

    return compact('locId', 'catId', 'prodId', 'userId', 'saleId');
}

test('rows from another business are invisible', function () {
    $b = otherBusiness();
    $f = BusinessContext::run($b, fn () => seedTenantFixtures());

    // Sanity: B can see its own rows.
    BusinessContext::run($b, function () use ($f) {
        expect(DB::table('products')->where('id', $f['prodId'])->first())->not->toBeNull();
    });

    expect(DB::table('locations')->where('id', $f['locId'])->first())->toBeNull()
        ->and(DB::table('categories')->where('id', $f['catId'])->first())->toBeNull()
        ->and(DB::table('products')->where('id', $f['prodId'])->first())->toBeNull()
        ->and(DB::table('sales')->where('id', $f['saleId'])->first())->toBeNull();
});

test('rows default to the current business', function () {
    $id = DB::table('categories')->insertGetId(['name' => 'Def'.uniqid(), 'created_at' => now(), 'updated_at' => now()]);

    expect((int) DB::table('categories')->where('id', $id)->value('business_id'))->toBe(1);
});

test('cannot insert a row for another business', function () {
    $b = otherBusiness();

    expect(fn () => DB::transaction(fn () => DB::table('categories')->insert([
        'name' => 'Foreign'.uniqid(), 'business_id' => $b->id, 'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(QueryException::class);
});

test('no context sees nothing', function () {
    seedTenantFixtures();
    expect(DB::table('products')->count())->toBeGreaterThan(0);

    BusinessContext::clear();
    expect(DB::table('products')->count())->toBe(0);

    // An empty-string GUC (set(null)) also means "no business".
    BusinessContext::set(null);
    expect(DB::table('products')->count())->toBe(0);
});

test('stock views are isolated', function () {
    $b = otherBusiness();
    $f = BusinessContext::run($b, fn () => seedTenantFixtures());

    BusinessContext::run($b, function () use ($f) {
        expect((int) DB::table('v_current_stock')->where('product_id', $f['prodId'])->where('location_id', $f['locId'])->value('current_stock'))->toBe(10);
    });

    expect(DB::table('v_current_stock')->where('product_id', $f['prodId'])->count())->toBe(0);
});

test('same category name allowed in two businesses', function () {
    $b = otherBusiness();
    $name = 'Shampoo'.uniqid();

    DB::table('categories')->insert(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    BusinessContext::run($b, fn () => DB::table('categories')->insert(['name' => $name, 'created_at' => now(), 'updated_at' => now()]));

    expect(BusinessContext::run($b, fn () => DB::table('categories')->where('name', $name)->count()))->toBe(1);

    expect(fn () => DB::transaction(fn () => DB::table('categories')->insert(['name' => $name, 'created_at' => now(), 'updated_at' => now()])))
        ->toThrow(QueryException::class);
});

test('trigger-written rows inherit business', function () {
    $b = otherBusiness();

    $result = BusinessContext::run($b, function () {
        $f = seedTenantFixtures();
        $purchaseId = DB::table('purchases')->insertGetId(['purchased_by' => $f['userId'], 'purchase_date' => today(), 'created_at' => now(), 'updated_at' => now()]);
        // Fires the SECURITY DEFINER trg_update_latest_cost trigger, which updates products.
        $itemId = DB::table('purchase_items')->insertGetId([
            'purchase_id' => $purchaseId, 'product_id' => $f['prodId'], 'quantity' => 20, 'unit_cost' => 77.25,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $movementId = DB::table('stock_movements')->insertGetId([
            'product_id' => $f['prodId'], 'location_id' => $f['locId'], 'movement_type' => 'purchase', 'quantity' => 20,
            'reference_type' => 'purchase', 'reference_id' => $purchaseId, 'unit_cost' => 77.25, 'performed_by' => $f['userId'], 'created_at' => now(),
        ]);

        return [
            'purchase' => DB::table('purchases')->where('id', $purchaseId)->value('business_id'),
            'item' => DB::table('purchase_items')->where('id', $itemId)->value('business_id'),
            'movement' => DB::table('stock_movements')->where('id', $movementId)->value('business_id'),
            'latest_cost' => DB::table('products')->where('id', $f['prodId'])->value('latest_cost'),
        ];
    });

    expect((int) $result['purchase'])->toBe($b->id)
        ->and((int) $result['item'])->toBe($b->id)
        ->and((int) $result['movement'])->toBe($b->id)
        ->and((float) $result['latest_cost'])->toBe(77.25);
});

test('latest-cost trigger cannot touch another business product', function () {
    $f1 = seedTenantFixtures();
    DB::table('products')->where('id', $f1['prodId'])->update(['latest_cost' => 10]);
    $b = otherBusiness();

    BusinessContext::run($b, function () use ($f1) {
        $f = seedTenantFixtures();
        $purchaseId = DB::table('purchases')->insertGetId(['purchased_by' => $f['userId'], 'purchase_date' => today(), 'created_at' => now(), 'updated_at' => now()]);
        // FK checks bypass RLS, so B can reference business 1's product id; the
        // SECURITY DEFINER trigger must still not update it.
        DB::table('purchase_items')->insert([
            'purchase_id' => $purchaseId, 'product_id' => $f1['prodId'], 'quantity' => 1, 'unit_cost' => 999,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    expect((float) DB::table('products')->where('id', $f1['prodId'])->value('latest_cost'))->toBe(10.0);
});
