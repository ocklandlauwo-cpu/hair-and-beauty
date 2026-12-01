<?php

use App\Models\Business;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Amounts are huge so the test sellers outrank any real sales in the dev DB
 * this month (tests run against the shared dev database in a transaction).
 */
function topSellersShop(string $prefix): int
{
    return DB::table('locations')->insertGetId([
        'name' => $prefix.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100,
        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function topSellersSale(int $locationId, int $userId, float $amount, bool $reverted = false, $date = null): void
{
    DB::table('sales')->insert([
        'location_id' => $locationId, 'sold_by' => $userId, 'payment_method' => 'nmb',
        'total_amount' => $amount, 'discount_amount' => 0, 'sale_date' => $date ?? now()->toDateString(),
        'is_reverted' => $reverted, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('ranks the top 4 sellers of the month by non-reverted sales for admins', function () {
    $shopA = topSellersShop('TopA');
    $shopB = topSellersShop('TopB');
    $s1 = User::factory()->seller()->create(['name' => 'Zz First', 'location_id' => $shopA]);
    $s2 = User::factory()->seller()->create(['name' => 'Zz Second', 'location_id' => $shopB]);
    $s3 = User::factory()->seller()->create(['name' => 'Zz Third', 'location_id' => $shopA]);
    $s4 = User::factory()->seller()->create(['name' => 'Zz Fourth', 'location_id' => $shopB]);
    $s5 = User::factory()->seller()->create(['name' => 'Zz Fifth', 'location_id' => $shopA]);

    topSellersSale($shopA, $s1->id, 950_000_000);
    topSellersSale($shopB, $s2->id, 940_000_000);
    topSellersSale($shopA, $s3->id, 930_000_000);
    topSellersSale($shopB, $s4->id, 920_000_000);
    topSellersSale($shopA, $s5->id, 910_000_000);
    // Reverted sales and last month's sales don't count.
    topSellersSale($shopA, $s5->id, 9_950_000_000, reverted: true);
    topSellersSale($shopA, $s5->id, 9_950_000_000, date: now()->subMonthNoOverflow()->startOfMonth()->toDateString());

    Sanctum::actingAs(User::factory()->admin()->create());

    $top = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.sales.top_sellers_month');

    expect($top)->toHaveCount(4)
        ->and(array_column($top, 'name'))->toBe(['Zz First', 'Zz Second', 'Zz Third', 'Zz Fourth'])
        ->and(array_column($top, 'rank'))->toBe([1, 2, 3, 4])
        ->and($top[0]['total'])->toBe('950000000.00');
});

it('shows the business-wide ranking to sellers without widening their own access', function () {
    $shopA = topSellersShop('TopSA');
    $shopB = topSellersShop('TopSB');
    $other = User::factory()->seller()->create(['name' => 'Zz Other Shop', 'location_id' => $shopB]);
    $seller = User::factory()->seller()->create(['name' => 'Zz Me', 'location_id' => $shopA]);
    topSellersSale($shopB, $other->id, 990_000_000);
    topSellersSale($shopA, $seller->id, 980_000_000);

    Sanctum::actingAs($seller);
    DB::statement("SELECT set_config('app.role', 'seller', false)");
    DB::statement('SELECT set_config(?, ?, false)', ['app.location_ids', json_encode([$shopA])]);

    try {
        $top = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.top_sellers_month');

        expect(array_slice(array_column($top, 'name'), 0, 2))->toBe(['Zz Other Shop', 'Zz Me']);

        // The ranking ran as admin; the seller's own role and shop scope are back.
        expect(DB::selectOne("SELECT current_setting('app.role', true) AS v")->v)->toBe('seller')
            ->and(DB::table('sales')->where('location_id', $shopB)->count())->toBe(0);
    } finally {
        DB::unprepared('RESET app.location_ids');
    }
});

it('never includes another business\'s sellers', function () {
    $b = Business::create([
        'name' => 'Top Other '.uniqid(), 'slug' => 'top-other-'.uniqid(), 'industry' => 'retail',
        'owner_name' => 'Test Owner', 'trial_ends_at' => now()->addDays(29)->toDateString(),
    ]);

    BusinessContext::run($b, function () use ($b) {
        $shop = topSellersShop('TopOther');
        $foreign = User::factory()->seller()->create([
            'name' => 'Zz Foreign Seller', 'location_id' => $shop, 'business_id' => $b->id,
        ]);
        topSellersSale($shop, $foreign->id, 9_950_000_000);
    });

    Sanctum::actingAs(User::factory()->admin()->create());

    $names = array_column($this->getJson('/api/v1/dashboard')->assertOk()->json('data.sales.top_sellers_month'), 'name');

    expect($names)->not->toContain('Zz Foreign Seller');
});
