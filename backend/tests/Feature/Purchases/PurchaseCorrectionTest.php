<?php

use App\Models\Business;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Services\Purchases\PurchaseCorrection;
use App\Support\BusinessContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * Purchase corrections: edit / add / delete lines and delete a whole purchase, correcting stock
 * through purchase_correction ledger rows (store first, then admin-chosen shops).
 */

/** A store, two shops, a product and an admin in business 1. No purchase yet. */
function pcFixtures(): array
{
    $now = now();
    $store = DB::table('locations')->insertGetId(['name' => 'PCStore'.uniqid(), 'type' => 'store', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $shopA = DB::table('locations')->insertGetId(['name' => 'PCShopA'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $shopB = DB::table('locations')->insertGetId(['name' => 'PCShopB'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $cat = DB::table('categories')->insertGetId(['name' => 'PCCat'.uniqid(), 'created_at' => $now, 'updated_at' => $now]);
    $prod = pcProduct($cat);
    $prod2 = pcProduct($cat);
    $admin = User::factory()->admin()->create();

    return compact('store', 'shopA', 'shopB', 'cat', 'prod', 'prod2', 'admin');
}

function pcProduct(int $cat): int
{
    return DB::table('products')->insertGetId(['category_id' => $cat, 'name' => 'PCProd'.uniqid(), 'wholesale_price' => 100, 'retail_price' => 150, 'created_at' => now(), 'updated_at' => now()]);
}

/** A purchase as PurchaseController@store writes it: lines plus 'purchase' movements at the store. */
function pcPurchase(array $f, array $lines, ?string $date = null): int
{
    $purchaseId = DB::table('purchases')->insertGetId([
        'purchased_by' => $f['admin']->id, 'purchase_date' => $date ?? today('Africa/Dar_es_Salaam')->toDateString(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach ($lines as [$productId, $qty, $cost]) {
        DB::table('purchase_items')->insert(['purchase_id' => $purchaseId, 'product_id' => $productId, 'quantity' => $qty, 'unit_cost' => $cost, 'created_at' => now(), 'updated_at' => now()]);
        pcMove($f, $productId, $f['store'], $qty, 'purchase', $purchaseId);
    }

    return $purchaseId;
}

function pcMove(array $f, int $productId, int $locationId, int $qty, string $type = 'adjustment', int $ref = 0): void
{
    DB::table('stock_movements')->insert([
        'product_id' => $productId, 'location_id' => $locationId, 'movement_type' => $type, 'quantity' => $qty,
        'reference_type' => $type === 'purchase' ? 'purchase' : 'test', 'reference_id' => $ref,
        'unit_cost' => 0, 'performed_by' => $f['admin']->id, 'created_at' => now(),
    ]);
}

/** Move stock from the store to a shop, the way a confirmed distribution does. */
function pcDistribute(array $f, int $productId, int $shop, int $qty): void
{
    pcMove($f, $productId, $f['store'], -$qty, 'distribution_out');
    pcMove($f, $productId, $shop, $qty, 'distribution_in');
}

function pcStock(int $productId, int $locationId): int
{
    return (int) DB::table('stock_movements')->where('product_id', $productId)->where('location_id', $locationId)->sum('quantity');
}

function pcItem(int $purchaseId, ?int $productId = null): PurchaseItem
{
    return PurchaseItem::where('purchase_id', $purchaseId)
        ->when($productId, fn ($q) => $q->where('product_id', $productId))
        ->orderBy('id')->firstOrFail();
}

function pcCorrections(int $purchaseId)
{
    return DB::table('stock_movements')->where('movement_type', 'purchase_correction')
        ->where('reference_type', 'purchase')->where('reference_id', $purchaseId)->orderBy('id')->get();
}

function pcLatestCost(int $productId): ?float
{
    $v = DB::table('products')->where('id', $productId)->value('latest_cost');

    return $v === null ? null : (float) $v;
}

function pcReadOnly(): void
{
    SubscriptionEntry::where('business_id', 1)->whereNull('voided_at')->update(['voided_at' => now()]);
    Business::whereKey(1)->update(['trial_ends_at' => now('Africa/Dar_es_Salaam')->subDays(8)->toDateString()]);
}

// ── Edit line: quantity ─────────────────────────────────────────────────────

test('increasing a line quantity adds the difference at the store', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    $item = pcItem($p);
    Sanctum::actingAs($f['admin']);

    $this->patchJson("/api/v1/purchases/{$p}/items/{$item->id}", ['quantity' => 14, 'reason' => 'Delivery note says 14'])
        ->assertOk()->assertJsonPath('data.quantity', '14.000');

    expect(pcStock($f['prod'], $f['store']))->toBe(14);
    $rows = pcCorrections($p);
    expect($rows)->toHaveCount(1)
        ->and((int) $rows[0]->quantity)->toBe(4)
        ->and((int) $rows[0]->location_id)->toBe($f['store'])
        ->and((float) $rows[0]->unit_cost)->toBe(50.0)
        ->and(DB::table('purchase_items')->where('id', $item->id)->value('quantity'))->toBe('14.000');
});

test('reducing within store stock removes only at the store', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    pcDistribute($f, $f['prod'], $f['shopA'], 3); // store 7, shop A 3
    $item = pcItem($p);
    Sanctum::actingAs($f['admin']);

    $this->patchJson("/api/v1/purchases/{$p}/items/{$item->id}", ['quantity' => 4, 'reason' => 'Typo'])->assertOk();

    expect(pcStock($f['prod'], $f['store']))->toBe(1)
        ->and(pcStock($f['prod'], $f['shopA']))->toBe(3);
    $rows = pcCorrections($p);
    expect($rows)->toHaveCount(1)->and((int) $rows[0]->quantity)->toBe(-6)->and((int) $rows[0]->location_id)->toBe($f['store']);
});

test('reducing beyond store stock needs allocations and takes from the chosen shops', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    pcDistribute($f, $f['prod'], $f['shopA'], 4);
    pcDistribute($f, $f['prod'], $f['shopB'], 4); // store 2, A 4, B 4
    $item = pcItem($p);
    Sanctum::actingAs($f['admin']);

    // Remove 7: 2 from the store, 5 from shops. Without allocations it is refused.
    $this->patchJson("/api/v1/purchases/{$p}/items/{$item->id}", ['quantity' => 3, 'reason' => 'Typo'])
        ->assertStatus(422)->assertJsonPath('code', 'allocation_mismatch');
    expect(pcCorrections($p))->toHaveCount(0);

    $this->patchJson("/api/v1/purchases/{$p}/items/{$item->id}", [
        'quantity' => 3, 'reason' => 'Typo',
        'allocations' => [['location_id' => $f['shopA'], 'quantity' => 4], ['location_id' => $f['shopB'], 'quantity' => 1]],
    ])->assertOk();

    expect(pcStock($f['prod'], $f['store']))->toBe(0)
        ->and(pcStock($f['prod'], $f['shopA']))->toBe(0)
        ->and(pcStock($f['prod'], $f['shopB']))->toBe(3);
    $rows = pcCorrections($p)->map(fn ($r) => [(int) $r->location_id, (int) $r->quantity])->all();
    expect($rows)->toBe([[$f['store'], -2], [$f['shopA'], -4], [$f['shopB'], -1]]);
});

test('allocations that do not add up to the remainder are refused', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    pcDistribute($f, $f['prod'], $f['shopA'], 8); // store 2
    $item = pcItem($p);
    Sanctum::actingAs($f['admin']);

    $this->patchJson("/api/v1/purchases/{$p}/items/{$item->id}", [
        'quantity' => 5, 'reason' => 'Typo', 'allocations' => [['location_id' => $f['shopA'], 'quantity' => 2]],
    ])->assertStatus(422)->assertJsonPath('code', 'allocation_mismatch')->assertJsonPath('details.required', '3.000')->assertJsonPath('details.allocated', '2.000');

    expect(pcCorrections($p))->toHaveCount(0)->and(pcItem($p)->quantity)->toBe('10.000');
});

test('an allocation above the shop stock is refused', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    pcDistribute($f, $f['prod'], $f['shopA'], 4);
    pcDistribute($f, $f['prod'], $f['shopB'], 4); // store 2
    $item = pcItem($p);
    Sanctum::actingAs($f['admin']);

    $this->patchJson("/api/v1/purchases/{$p}/items/{$item->id}", [
        'quantity' => 3, 'reason' => 'Typo', 'allocations' => [['location_id' => $f['shopA'], 'quantity' => 5]],
    ])->assertStatus(422)->assertJsonPath('code', 'allocation_mismatch');

    expect(pcCorrections($p))->toHaveCount(0);
});

test('allocations naming the store or another business location are refused', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    pcDistribute($f, $f['prod'], $f['shopA'], 8); // store 2
    $item = pcItem($p);
    $other = Business::create(['name' => 'PC Other', 'slug' => 'pc-other-'.uniqid(), 'owner_name' => 'Owner', 'industry' => 'retail']);
    $otherShop = BusinessContext::run($other, fn () => DB::table('locations')->insertGetId(['name' => 'Theirs', 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]));
    Sanctum::actingAs($f['admin']);

    foreach ([$f['store'], $otherShop] as $loc) {
        $this->patchJson("/api/v1/purchases/{$p}/items/{$item->id}", [
            'quantity' => 7, 'reason' => 'Typo', 'allocations' => [['location_id' => $loc, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonPath('code', 'allocation_mismatch');
    }

    expect(pcCorrections($p))->toHaveCount(0);
});

test('a removal larger than all remaining stock is refused with removable and writes nothing', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    pcDistribute($f, $f['prod'], $f['shopA'], 6);
    pcMove($f, $f['prod'], $f['shopA'], -5, 'sale'); // store 4, shop A 1: 5 remain, 5 sold
    $item = pcItem($p);
    Sanctum::actingAs($f['admin']);

    $this->deleteJson("/api/v1/purchases/{$p}/items/{$item->id}", [
        'reason' => 'Entered twice', 'allocations' => [['location_id' => $f['shopA'], 'quantity' => 1]],
    ])->assertStatus(422)
        ->assertJsonPath('code', 'insufficient_stock_for_correction')
        ->assertJsonPath('removable', '5.000')
        ->assertJsonPath('required', '10.000');

    expect(pcCorrections($p))->toHaveCount(0)
        ->and(PurchaseItem::whereKey($item->id)->exists())->toBeTrue()
        ->and(DB::table('purchase_adjustments')->where('purchase_id', $p)->count())->toBe(0);
});

// ── latest_cost ─────────────────────────────────────────────────────────────

test('a unit cost edit updates latest_cost only when the line is the most recent', function () {
    $f = pcFixtures();
    $old = pcPurchase($f, [[$f['prod'], 5, 40]], today('Africa/Dar_es_Salaam')->subDays(5)->toDateString());
    $new = pcPurchase($f, [[$f['prod'], 5, 60]]);
    DB::table('products')->where('id', $f['prod'])->update(['latest_cost' => 60]);
    Sanctum::actingAs($f['admin']);

    // Older line: latest_cost stays with the newer purchase.
    $this->patchJson("/api/v1/purchases/{$old}/items/".pcItem($old)->id, ['unit_cost' => 45, 'reason' => 'Invoice price'])
        ->assertOk()->assertJsonPath('data.unit_cost', '45.00');
    expect(pcLatestCost($f['prod']))->toBe(60.0);

    // Latest line: latest_cost follows the edit.
    $this->patchJson("/api/v1/purchases/{$new}/items/".pcItem($new)->id, ['unit_cost' => 65, 'reason' => 'Invoice price'])->assertOk();
    expect(pcLatestCost($f['prod']))->toBe(65.0)->and(pcCorrections($new))->toHaveCount(0);
});

test('deleting the latest line falls back to the next most recent; deleting the only line leaves latest_cost alone', function () {
    $f = pcFixtures();
    $older = pcPurchase($f, [[$f['prod'], 5, 40]], today('Africa/Dar_es_Salaam')->subDays(3)->toDateString());
    $newer = pcPurchase($f, [[$f['prod'], 5, 60]]);
    DB::table('products')->where('id', $f['prod'])->update(['latest_cost' => 60]);
    Sanctum::actingAs($f['admin']);

    $this->deleteJson("/api/v1/purchases/{$newer}/items/".pcItem($newer)->id, ['reason' => 'Duplicate'])->assertOk();
    expect(pcLatestCost($f['prod']))->toBe(40.0);

    // prod2 has one line only.
    $only = pcPurchase($f, [[$f['prod2'], 3, 70]]);
    DB::table('products')->where('id', $f['prod2'])->update(['latest_cost' => 70]);
    $this->deleteJson("/api/v1/purchases/{$only}/items/".pcItem($only)->id, ['reason' => 'Wrong product'])->assertOk();
    expect(pcLatestCost($f['prod2']))->toBe(70.0)
        ->and(pcStock($f['prod2'], $f['store']))->toBe(0);
});

test('adding a line to an older purchase does not take over latest_cost', function () {
    $f = pcFixtures();
    $older = pcPurchase($f, [[$f['prod'], 5, 40]], today('Africa/Dar_es_Salaam')->subDays(3)->toDateString());
    pcPurchase($f, [[$f['prod'], 5, 60]]);
    DB::table('products')->where('id', $f['prod'])->update(['latest_cost' => 60]);
    Sanctum::actingAs($f['admin']);

    $this->postJson("/api/v1/purchases/{$older}/items", [
        'product_id' => $f['prod'], 'quantity' => 2, 'unit_cost' => 55, 'batch_number' => 'B-1', 'expiry_date' => '2027-06-30', 'reason' => 'Missed a line',
    ])->assertCreated()->assertJsonPath('data.quantity', '2.000');

    // The insert trigger sets 55; the recompute restores the newer purchase's 60.
    expect(pcLatestCost($f['prod']))->toBe(60.0)
        ->and(pcStock($f['prod'], $f['store']))->toBe(12);

    $line = PurchaseItem::where('purchase_id', $older)->orderByDesc('id')->first();
    $batch = DB::table('batches')->where('id', $line->batch_id)->first();
    expect($batch->batch_number)->toBe('B-1')
        ->and(DB::table('stock_movements')->where('reference_type', 'purchase')->where('reference_id', $older)
            ->where('movement_type', 'purchase')->where('batch_id', $line->batch_id)->value('quantity'))->toBe('2.000');
});

// ── Delete purchase ─────────────────────────────────────────────────────────

test('deleting a purchase reverses every line and soft-deletes it', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50], [$f['prod2'], 4, 30]]);
    pcDistribute($f, $f['prod'], $f['shopA'], 7); // prod: store 3, A 7
    Sanctum::actingAs($f['admin']);

    $this->deleteJson("/api/v1/purchases/{$p}", [
        'reason' => 'Entered twice',
        'allocations' => [$f['prod'] => [['location_id' => $f['shopA'], 'quantity' => 7]]],
    ])->assertOk();

    expect(pcStock($f['prod'], $f['store']))->toBe(0)
        ->and(pcStock($f['prod'], $f['shopA']))->toBe(0)
        ->and(pcStock($f['prod2'], $f['store']))->toBe(0);
    $purchase = Purchase::find($p);
    expect($purchase->deleted_at)->not->toBeNull()
        ->and($purchase->deleted_by)->toBe($f['admin']->id)
        ->and($purchase->delete_reason)->toBe('Entered twice');

    $adj = DB::table('purchase_adjustments')->where('purchase_id', $p)->where('action', 'delete_purchase')->first();
    expect($adj)->not->toBeNull()->and($adj->reason)->toBe('Entered twice');

    // A deleted purchase can no longer be corrected.
    $this->deleteJson("/api/v1/purchases/{$p}", ['reason' => 'Again'])->assertNotFound();
});

test('deleting a purchase is atomic: an invalid allocation for the second product changes nothing', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50], [$f['prod2'], 4, 30]]);
    pcDistribute($f, $f['prod2'], $f['shopA'], 4); // prod2: store 0, A 4
    Sanctum::actingAs($f['admin']);

    $this->deleteJson("/api/v1/purchases/{$p}", [
        'reason' => 'Entered twice',
        'allocations' => [$f['prod2'] => [['location_id' => $f['shopA'], 'quantity' => 5]]],
    ])->assertStatus(422)->assertJsonPath('code', 'allocation_mismatch')->assertJsonPath('details.product_id', $f['prod2']);

    expect(pcCorrections($p))->toHaveCount(0)
        ->and(pcStock($f['prod'], $f['store']))->toBe(10)
        ->and(Purchase::find($p)->deleted_at)->toBeNull()
        ->and(DB::table('purchase_adjustments')->where('purchase_id', $p)->count())->toBe(0);
});

// ── Window, roles, read-only ───────────────────────────────────────────────

test('a purchase older than 30 days cannot be corrected; exactly 30 days can', function () {
    $f = pcFixtures();
    $tooOld = pcPurchase($f, [[$f['prod'], 10, 50]], today('Africa/Dar_es_Salaam')->subDays(31)->toDateString());
    $edge = pcPurchase($f, [[$f['prod2'], 10, 50]], today('Africa/Dar_es_Salaam')->subDays(30)->toDateString());
    Sanctum::actingAs($f['admin']);

    $this->patchJson("/api/v1/purchases/{$tooOld}/items/".pcItem($tooOld)->id, ['quantity' => 11, 'reason' => 'x'])
        ->assertStatus(422)->assertJsonPath('code', 'correction_window_closed');
    $this->postJson("/api/v1/purchases/{$tooOld}/items", ['product_id' => $f['prod'], 'quantity' => 1, 'unit_cost' => 1, 'reason' => 'x'])
        ->assertStatus(422)->assertJsonPath('code', 'correction_window_closed');
    $this->deleteJson("/api/v1/purchases/{$tooOld}/items/".pcItem($tooOld)->id, ['reason' => 'x'])
        ->assertStatus(422)->assertJsonPath('code', 'correction_window_closed');
    $this->deleteJson("/api/v1/purchases/{$tooOld}", ['reason' => 'x'])
        ->assertStatus(422)->assertJsonPath('code', 'correction_window_closed');

    $this->patchJson("/api/v1/purchases/{$edge}/items/".pcItem($edge)->id, ['quantity' => 11, 'reason' => 'x'])->assertOk();
    expect(pcCorrections($tooOld))->toHaveCount(0);
});

test('store keepers and sellers cannot correct purchases', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    $item = pcItem($p);

    foreach ([User::factory()->storeKeeper()->create(['location_id' => $f['store']]), User::factory()->seller()->create(['location_id' => $f['shopA']])] as $user) {
        Sanctum::actingAs($user);
        $this->patchJson("/api/v1/purchases/{$p}/items/{$item->id}", ['quantity' => 11, 'reason' => 'x'])->assertForbidden();
        $this->postJson("/api/v1/purchases/{$p}/items", ['product_id' => $f['prod'], 'quantity' => 1, 'unit_cost' => 1, 'reason' => 'x'])->assertForbidden();
        $this->deleteJson("/api/v1/purchases/{$p}/items/{$item->id}", ['reason' => 'x'])->assertForbidden();
        $this->deleteJson("/api/v1/purchases/{$p}", ['reason' => 'x'])->assertForbidden();
        $this->getJson("/api/v1/purchases/{$p}/adjustments")->assertForbidden();
        $this->getJson("/api/v1/purchases/{$p}/items/{$item->id}/availability?remove=1")->assertForbidden();
    }

    expect(pcCorrections($p))->toHaveCount(0);
});

test('a read-only business cannot correct purchases', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    pcReadOnly();
    Sanctum::actingAs($f['admin']);

    $this->patchJson("/api/v1/purchases/{$p}/items/".pcItem($p)->id, ['quantity' => 11, 'reason' => 'x'])
        ->assertForbidden()->assertJsonPath('code', 'subscription_read_only');
    $this->deleteJson("/api/v1/purchases/{$p}", ['reason' => 'x'])
        ->assertForbidden()->assertJsonPath('code', 'subscription_read_only');
});

test('a reason is required and at most 500 characters', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    Sanctum::actingAs($f['admin']);

    $this->patchJson("/api/v1/purchases/{$p}/items/".pcItem($p)->id, ['quantity' => 11])->assertJsonValidationErrors('reason');
    $this->deleteJson("/api/v1/purchases/{$p}", ['reason' => str_repeat('a', 501)])->assertJsonValidationErrors('reason');
});

test('another business purchase is not found', function () {
    $f = pcFixtures();
    $other = Business::create(['name' => 'PC Other', 'slug' => 'pc-other-'.uniqid(), 'owner_name' => 'Owner', 'industry' => 'retail']);
    $theirs = BusinessContext::run($other, function () {
        $u = DB::table('users')->insertGetId(['name' => 'B', 'email' => uniqid().'@pcb.test', 'password' => 'x', 'role' => 'admin', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('purchases')->insertGetId(['purchased_by' => $u, 'purchase_date' => today(), 'created_at' => now(), 'updated_at' => now()]);
    });
    Sanctum::actingAs($f['admin']);

    $this->deleteJson("/api/v1/purchases/{$theirs}", ['reason' => 'x'])->assertNotFound();
    $this->postJson("/api/v1/purchases/{$theirs}/items", ['product_id' => $f['prod'], 'quantity' => 1, 'unit_cost' => 1, 'reason' => 'x'])->assertNotFound();
});

test('a unit cost beyond the column precision is a 422, not a 500', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    Sanctum::actingAs($f['admin']);

    $this->postJson("/api/v1/purchases/{$p}/items", ['product_id' => $f['prod2'], 'quantity' => 1, 'unit_cost' => 10000000000, 'reason' => 'x'])
        ->assertStatus(422)->assertJsonValidationErrors('unit_cost');
    $this->patchJson("/api/v1/purchases/{$p}/items/".pcItem($p)->id, ['unit_cost' => 10000000000, 'reason' => 'x'])
        ->assertStatus(422)->assertJsonValidationErrors('unit_cost');
});

// ── Audit ───────────────────────────────────────────────────────────────────

test('every correction writes an audit row with old, new and allocations', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    pcDistribute($f, $f['prod'], $f['shopA'], 9); // store 1
    $item = pcItem($p);
    Sanctum::actingAs($f['admin']);

    $alloc = [['location_id' => $f['shopA'], 'quantity' => 2]];
    $this->patchJson("/api/v1/purchases/{$p}/items/{$item->id}", ['quantity' => 7, 'unit_cost' => 52, 'reason' => 'Recount', 'allocations' => $alloc])->assertOk();
    $this->postJson("/api/v1/purchases/{$p}/items", ['product_id' => $f['prod2'], 'quantity' => 3, 'unit_cost' => 20, 'reason' => 'Missed'])->assertCreated();
    $added = pcItem($p, $f['prod2']);
    $this->deleteJson("/api/v1/purchases/{$p}/items/{$added->id}", ['reason' => 'Wrong product'])->assertOk();

    $res = $this->getJson("/api/v1/purchases/{$p}/adjustments")->assertOk()->json('data');
    expect(collect($res)->pluck('action')->all())->toBe(['edit_line', 'add_line', 'delete_line']);

    [$edit, $add, $del] = $res;
    expect($edit['purchase_item_id'])->toBe($item->id)
        ->and($edit['old'])->toEqual(['quantity' => 10, 'unit_cost' => '50.00'])
        ->and($edit['new'])->toEqual(['quantity' => 7, 'unit_cost' => '52.00'])
        ->and($edit['allocations'])->toEqual(['store' => ['location_id' => $f['store'], 'quantity' => 1], 'shops' => $alloc])
        ->and($edit['reason'])->toBe('Recount')
        ->and($edit['performed_by'])->toBe($f['admin']->id)
        ->and($edit['performed_by_name'])->toBe($f['admin']->name)
        ->and($add['old'])->toBeNull()
        ->and($add['new'])->toMatchArray(['product_id' => $f['prod2'], 'quantity' => 3])
        ->and($del['old'])->toMatchArray(['product_id' => $f['prod2'], 'quantity' => 3])
        ->and($del['new'])->toBeNull();
});

test('the adjustments list names every product it refers to, including deleted lines', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50], [$f['prod2'], 4, 20]]);
    $second = pcItem($p, $f['prod2']);
    Sanctum::actingAs($f['admin']);

    $this->patchJson("/api/v1/purchases/{$p}/items/{$second->id}", ['unit_cost' => 21, 'reason' => 'Cost typo'])->assertOk();
    $this->deleteJson("/api/v1/purchases/{$p}/items/{$second->id}", ['reason' => 'Wrong product'])->assertOk();
    $this->deleteJson("/api/v1/purchases/{$p}", ['reason' => 'Duplicate'])->assertOk();

    $res = $this->getJson("/api/v1/purchases/{$p}/adjustments")->assertOk();
    $names = DB::table('products')->whereIn('id', [$f['prod'], $f['prod2']])->pluck('name', 'id');

    // prod2's line no longer exists, yet both its edit and its delete are named.
    expect($res->json('products'))->toEqual([(string) $f['prod'] => $names[$f['prod']], (string) $f['prod2'] => $names[$f['prod2']]])
        ->and(collect($res->json('data'))->pluck('product_id')->all())->toBe([$f['prod2'], $f['prod2'], null]);
});

test('the adjustments products map is an empty object when there are no corrections', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    Sanctum::actingAs($f['admin']);

    $raw = $this->getJson("/api/v1/purchases/{$p}/adjustments")->assertOk()->getContent();
    expect($raw)->toContain('"products":{}');
});

// ── Listing ─────────────────────────────────────────────────────────────────

test('a deleted purchase is hidden from the list unless an admin asks for it, and only admins can open it', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    Sanctum::actingAs($f['admin']);
    $this->deleteJson("/api/v1/purchases/{$p}", ['reason' => 'Duplicate'])->assertOk();

    // The list is paginated by newest first; this test's purchase is the newest.
    $ids = fn ($res) => collect($res->json('data'))->pluck('id')->all();
    expect($ids($this->getJson('/api/v1/purchases')->assertOk()))->not->toContain($p);
    $withDeleted = $this->getJson('/api/v1/purchases?include_deleted=1')->assertOk();
    expect($ids($withDeleted))->toContain($p);
    expect(collect($withDeleted->json('data'))->firstWhere('id', $p)['delete_reason'])->toBe('Duplicate');
    $this->getJson("/api/v1/purchases/{$p}")->assertOk()->assertJsonPath('data.delete_reason', 'Duplicate');

    Sanctum::actingAs(User::factory()->storeKeeper()->create(['location_id' => $f['store']]));
    expect($ids($this->getJson('/api/v1/purchases?include_deleted=1')->assertOk()))->not->toContain($p);
    $this->getJson("/api/v1/purchases/{$p}")->assertNotFound();
});

// ── Availability ────────────────────────────────────────────────────────────

test('availability reports store and shop stock and whether allocations are needed', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    pcDistribute($f, $f['prod'], $f['shopA'], 6); // store 4, A 6, B 0
    $item = pcItem($p);
    Sanctum::actingAs($f['admin']);

    $data = $this->getJson("/api/v1/purchases/{$p}/items/{$item->id}/availability?remove=7")->assertOk()->json('data');

    expect($data['store'])->toMatchArray(['location_id' => $f['store'], 'stock' => '4.000'])
        ->and($data['removable'])->toBe('10.000')
        ->and($data['required'])->toBe('7.000')
        ->and($data['needs_allocation'])->toBeTrue();
    $shops = collect($data['shops'])->keyBy('location_id');
    expect($shops[$f['shopA']])->toMatchArray(['stock' => '6.000'])
        ->and($shops->has($f['store']))->toBeFalse()
        ->and(array_keys($data['shops'][0]))->toBe(['location_id', 'name', 'stock']);

    $small = $this->getJson("/api/v1/purchases/{$p}/items/{$item->id}/availability?remove=3")->assertOk()->json('data');
    expect($small['needs_allocation'])->toBeFalse();
});

// ── Concurrency ─────────────────────────────────────────────────────────────

test('a correction waits for the per-product advisory lock held by another transaction', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    $item = pcItem($p);

    // A second, independent connection takes the lock a concurrent correction would hold.
    $other = DB::connection('pgsql_owner');
    $other->beginTransaction();
    try {
        $other->statement("SELECT pg_advisory_xact_lock(hashtext('purchase_correction'), ?::int)", [$f['prod']]);

        DB::statement("SET LOCAL lock_timeout = '300ms'");
        expect(fn () => app(PurchaseCorrection::class)->editLine($item, 4, null, 'Race', [], $f['admin']))
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $other->rollBack();
    }

    expect(pcCorrections($p))->toHaveCount(0)->and(pcItem($p)->quantity)->toBe('10.000');
});

test('two reductions against the same store stock: only the one that fits succeeds', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 5, 50], [$f['prod'], 5, 50]]);
    pcMove($f, $f['prod'], $f['store'], -4, 'sale'); // store 6: both lines cannot lose 4 each
    $lines = PurchaseItem::where('purchase_id', $p)->orderBy('id')->get();
    $svc = app(PurchaseCorrection::class);

    $svc->editLine($lines[0], 1, null, 'First', [], $f['admin']);
    expect(pcStock($f['prod'], $f['store']))->toBe(2);

    expect(fn () => $svc->editLine($lines[1]->fresh(), 1, null, 'Second', [], $f['admin']))
        ->toThrow(App\Services\Purchases\PurchaseCorrectionException::class);
    expect(pcStock($f['prod'], $f['store']))->toBe(2)->and($lines[1]->fresh()->quantity)->toBe('5.000');
});

test('an inactive shop is neither counted nor accepted for a take-back', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    pcDistribute($f, $f['prod'], $f['shopA'], 4);
    pcDistribute($f, $f['prod'], $f['shopB'], 4); // store 2
    DB::table('locations')->where('id', $f['shopB'])->update(['is_active' => false]);
    $item = pcItem($p);
    Sanctum::actingAs($f['admin']);

    $shops = $this->getJson("/api/v1/purchases/{$p}/items/{$item->id}/availability?remove=7")->json('data.shops');
    expect(array_column($shops, 'location_id'))->toBe([$f['shopA']]);

    $this->patchJson("/api/v1/purchases/{$p}/items/{$item->id}", [
        'quantity' => 6, 'reason' => 'Typo', 'allocations' => [['location_id' => $f['shopB'], 'quantity' => 2]],
    ])->assertStatus(422)->assertJsonPath('code', 'allocation_mismatch');
    expect(pcCorrections($p))->toHaveCount(0);
});

test('an inactive product cannot be added to a purchase by a correction', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 5, 40]]);
    DB::table('products')->where('id', $f['prod2'])->update(['is_active' => false]);
    Sanctum::actingAs($f['admin']);

    $this->postJson("/api/v1/purchases/{$p}/items", ['product_id' => $f['prod2'], 'quantity' => 2, 'unit_cost' => 55, 'reason' => 'Missed a line'])
        ->assertStatus(422)->assertJsonPath('errors.product_id.0', 'This product is inactive. Activate it before adding it to a purchase.');
});

test('a quantity increase is audited with where the extra stock went', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 10, 50]]);
    $item = pcItem($p);
    Sanctum::actingAs($f['admin']);

    $this->patchJson("/api/v1/purchases/{$p}/items/{$item->id}", ['quantity' => 13, 'reason' => 'Delivery note says 13'])->assertOk();

    $audit = json_decode(DB::table('purchase_adjustments')->where('purchase_id', $p)->latest('id')->value('allocations'), true);
    expect($audit['store'])->toEqual(['location_id' => $f['store'], 'quantity' => '3.000'])
        ->and($audit['shops'])->toBe([])
        ->and($audit['added'])->toBeTrue();
});

test('a correction can add a line to an existing batch of the product, and only of that product', function () {
    $f = pcFixtures();
    $p = pcPurchase($f, [[$f['prod'], 5, 40]]);
    $batch = DB::table('batches')->insertGetId(['product_id' => $f['prod'], 'batch_number' => 'OLD-1', 'expiry_date' => '2027-01-31', 'created_at' => now(), 'updated_at' => now()]);
    $otherBatch = DB::table('batches')->insertGetId(['product_id' => $f['prod2'], 'batch_number' => 'X-9', 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($f['admin']);

    $this->postJson("/api/v1/purchases/{$p}/items", ['product_id' => $f['prod'], 'quantity' => 2, 'unit_cost' => 40, 'batch_id' => $otherBatch, 'reason' => 'Missed'])
        ->assertStatus(422)->assertJsonPath('errors.batch_id.0', 'The batch does not belong to this product.');

    $id = $this->postJson("/api/v1/purchases/{$p}/items", ['product_id' => $f['prod'], 'quantity' => 2, 'unit_cost' => 40, 'batch_id' => $batch, 'reason' => 'Missed'])
        ->assertCreated()->json('data.id');
    expect((int) DB::table('purchase_items')->where('id', $id)->value('batch_id'))->toBe($batch)
        ->and(DB::table('batches')->where('product_id', $f['prod'])->count())->toBe(1);
});
