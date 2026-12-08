<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

// Dates far in the past keep the dev database's real purchases out of the range.
it('sums purchase lines per month, counts purchases once, and skips deleted purchases', function () {
    $admin = User::factory()->admin()->create();
    $now = now();
    $catId = DB::table('categories')->insertGetId(['name' => 'PBMCat'.uniqid(), 'created_at' => $now, 'updated_at' => $now]);
    $prodId = DB::table('products')->insertGetId(['category_id' => $catId, 'name' => 'PBMProd'.uniqid(), 'wholesale_price' => 100, 'retail_price' => 150, 'created_at' => $now, 'updated_at' => $now]);

    $purchase = function (string $date, array $lines, bool $deleted = false) use ($admin, $prodId, $now) {
        $id = DB::table('purchases')->insertGetId([
            'purchased_by' => $admin->id, 'purchase_date' => $date,
            'deleted_at' => $deleted ? $now : null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach ($lines as [$qty, $cost]) {
            DB::table('purchase_items')->insert(['purchase_id' => $id, 'product_id' => $prodId, 'quantity' => $qty, 'unit_cost' => $cost, 'created_at' => $now, 'updated_at' => $now]);
        }
    };

    $purchase('2001-03-05', [[10, 50], [2, 250]]);   // 1000
    $purchase('2001-03-20', [[1, 300]]);             // 300
    $purchase('2001-03-25', [[100, 100]], deleted: true);
    $purchase('2001-04-02', [[4, 25]]);              // 100

    Sanctum::actingAs($admin);
    $rows = $this->getJson('/api/v1/charts/purchases-by-month?from=2001-01-01&to=2001-12-31')
        ->assertOk()
        ->json('data');

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['month'])->toBe('2001-03')
        ->and((float) $rows[0]['total'])->toBe(1300.0)
        ->and($rows[0]['count'])->toBe(2)
        ->and($rows[1]['month'])->toBe('2001-04')
        ->and((float) $rows[1]['total'])->toBe(100.0)
        ->and($rows[1]['count'])->toBe(1);
});
