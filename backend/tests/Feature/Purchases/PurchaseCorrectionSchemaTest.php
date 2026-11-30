<?php

use App\Models\Business;
use App\Models\Purchase;
use App\Models\PurchaseAdjustment;
use App\Support\BusinessContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** A store, product, admin user, purchase and one purchase line in the current business. */
function purchaseCorrectionFixtures(): array
{
    $now = now();
    $locId = DB::table('locations')->insertGetId(['name' => 'PCLoc'.uniqid(), 'type' => 'store', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $catId = DB::table('categories')->insertGetId(['name' => 'PCCat'.uniqid(), 'created_at' => $now, 'updated_at' => $now]);
    $prodId = DB::table('products')->insertGetId(['category_id' => $catId, 'name' => 'PCProd'.uniqid(), 'wholesale_price' => 100, 'retail_price' => 150, 'created_at' => $now, 'updated_at' => $now]);
    $userId = DB::table('users')->insertGetId(['name' => 'PCUser', 'email' => uniqid().'@pc.test', 'password' => 'x', 'role' => 'admin', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $purchaseId = DB::table('purchases')->insertGetId(['purchased_by' => $userId, 'purchase_date' => today(), 'created_at' => $now, 'updated_at' => $now]);
    $itemId = DB::table('purchase_items')->insertGetId(['purchase_id' => $purchaseId, 'product_id' => $prodId, 'quantity' => 10, 'unit_cost' => 50, 'created_at' => $now, 'updated_at' => $now]);

    return compact('locId', 'prodId', 'userId', 'purchaseId', 'itemId');
}

function purchaseCorrectionBusiness(): Business
{
    return Business::create(['name' => 'PC Other', 'slug' => 'pc-other-'.uniqid(), 'owner_name' => 'Owner', 'industry' => 'retail']);
}

function insertAdjustment(array $f, array $overrides = []): int
{
    return DB::table('purchase_adjustments')->insertGetId([
        'purchase_id' => $f['purchaseId'], 'purchase_item_id' => $f['itemId'], 'action' => 'edit_line',
        'old' => json_encode(['quantity' => 10]), 'new' => json_encode(['quantity' => 8]),
        'reason' => 'Miscounted delivery', 'performed_by' => $f['userId'],
        'created_at' => now(), 'updated_at' => now(), ...$overrides,
    ]);
}

test('stock_movements accepts a purchase_correction movement and still rejects unknown types', function () {
    $f = purchaseCorrectionFixtures();
    $row = [
        'product_id' => $f['prodId'], 'location_id' => $f['locId'], 'quantity' => -2,
        'reference_type' => 'purchase_item', 'reference_id' => $f['itemId'], 'unit_cost' => 50,
        'performed_by' => $f['userId'], 'created_at' => now(),
    ];

    DB::table('stock_movements')->insert([...$row, 'movement_type' => 'purchase_correction']);
    expect(DB::table('stock_movements')->where('movement_type', 'purchase_correction')->where('reference_id', $f['itemId'])->count())->toBe(1);

    expect(fn () => DB::transaction(fn () => DB::table('stock_movements')->insert([...$row, 'movement_type' => 'bogus'])))
        ->toThrow(QueryException::class, 'stock_movements_movement_type_check');
});

test('an admin can delete a purchase line; a store keeper deletes nothing', function () {
    $f = purchaseCorrectionFixtures();

    $keeperDeleted = BusinessContext::run(1, fn () => DB::delete('DELETE FROM purchase_items WHERE id = ?', [$f['itemId']]), 'store_keeper');
    expect($keeperDeleted)->toBe(0)
        ->and(DB::table('purchase_items')->where('id', $f['itemId'])->exists())->toBeTrue();

    expect(DB::delete('DELETE FROM purchase_items WHERE id = ?', [$f['itemId']]))->toBe(1);
});

test('purchases carry deleted_at, deleted_by and delete_reason, and deleted_by must be a user of the same business', function () {
    $f = purchaseCorrectionFixtures();

    DB::table('purchases')->where('id', $f['purchaseId'])->update([
        'deleted_at' => now(), 'deleted_by' => $f['userId'], 'delete_reason' => 'Duplicate entry',
    ]);
    $p = Purchase::find($f['purchaseId']);
    expect($p->deleted_at)->not->toBeNull()
        ->and($p->deletedBy->id)->toBe($f['userId'])
        ->and($p->delete_reason)->toBe('Duplicate entry')
        ->and(Purchase::notDeleted()->whereKey($f['purchaseId'])->exists())->toBeFalse();

    $b = purchaseCorrectionBusiness();
    $otherUser = BusinessContext::run($b, fn () => DB::table('users')->insertGetId([
        'name' => 'B', 'email' => uniqid().'@pcb.test', 'password' => 'x', 'role' => 'admin', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));

    expect(fn () => DB::transaction(fn () => DB::table('purchases')->where('id', $f['purchaseId'])->update(['deleted_by' => $otherUser])))
        ->toThrow(QueryException::class, 'foreign key');
});

test('a purchase adjustment defaults its business, is invisible to another business, and is admin only', function () {
    $f = purchaseCorrectionFixtures();
    $id = insertAdjustment($f, ['allocations' => json_encode([['location_id' => $f['locId'], 'quantity' => 2]])]);

    expect((int) DB::table('purchase_adjustments')->where('id', $id)->value('business_id'))->toBe(1);

    $adj = PurchaseAdjustment::find($id);
    expect($adj->old)->toBe(['quantity' => 10])
        ->and($adj->new)->toBe(['quantity' => 8])
        // jsonb does not keep key order.
        ->and($adj->allocations)->toEqual([['location_id' => $f['locId'], 'quantity' => 2]])
        ->and($adj->purchase->id)->toBe($f['purchaseId'])
        ->and(Purchase::find($f['purchaseId'])->adjustments()->pluck('id')->all())->toBe([$id]);

    $b = purchaseCorrectionBusiness();
    expect(BusinessContext::run($b, fn () => DB::table('purchase_adjustments')->where('id', $id)->count()))->toBe(0);

    foreach (['seller', 'store_keeper'] as $role) {
        expect(BusinessContext::run(1, fn () => DB::table('purchase_adjustments')->where('id', $id)->count(), $role))->toBe(0);
        expect(fn () => BusinessContext::run(1, fn () => DB::transaction(fn () => insertAdjustment($f)), $role))
            ->toThrow(QueryException::class, 'row-level security');
    }
});

test('a purchase adjustment rejects unknown actions and keeps its row when the line is deleted', function () {
    $f = purchaseCorrectionFixtures();

    expect(fn () => DB::transaction(fn () => insertAdjustment($f, ['action' => 'rename'])))
        ->toThrow(QueryException::class, 'purchase_adjustments_action_check');

    foreach (['edit_line', 'add_line', 'delete_line', 'delete_purchase'] as $action) {
        insertAdjustment($f, ['action' => $action]);
    }

    DB::delete('DELETE FROM purchase_items WHERE id = ?', [$f['itemId']]);
    expect(DB::table('purchase_adjustments')->where('purchase_item_id', $f['itemId'])->count())->toBe(4);
});

test('a purchase adjustment cannot reference another business purchase or user', function () {
    $f = purchaseCorrectionFixtures();
    $b = purchaseCorrectionBusiness();
    $fb = BusinessContext::run($b, fn () => purchaseCorrectionFixtures());

    expect(fn () => DB::transaction(fn () => insertAdjustment($f, ['purchase_id' => $fb['purchaseId']])))
        ->toThrow(QueryException::class, 'foreign key');
    expect(fn () => DB::transaction(fn () => insertAdjustment($f, ['performed_by' => $fb['userId']])))
        ->toThrow(QueryException::class, 'foreign key');
});
