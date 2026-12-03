<?php

use App\Models\Business;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Amounts are huge so the test shops outrank any real sales in the dev DB
 * this month (tests run against the shared dev database in a transaction).
 */
function topShopsShop(string $name): int
{
    return DB::table('locations')->insertGetId([
        'name' => $name.' '.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100,
        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function topShopsSale(int $locationId, int $userId, float $amount, bool $reverted = false, $date = null): void
{
    DB::table('sales')->insert([
        'location_id' => $locationId, 'sold_by' => $userId, 'payment_method' => 'nmb',
        'total_amount' => $amount, 'discount_amount' => 0, 'sale_date' => $date ?? now()->toDateString(),
        'is_reverted' => $reverted, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('ranks the top 4 shops of the month by accumulated non-reverted sales for admins', function () {
    $shops = [];
    foreach (['Zz First', 'Zz Second', 'Zz Third', 'Zz Fourth', 'Zz Fifth'] as $name) {
        $shops[$name] = topShopsShop($name);
    }
    $sellerA = User::factory()->seller()->create(['location_id' => $shops['Zz First']]);
    $sellerB = User::factory()->seller()->create(['location_id' => $shops['Zz First']]);
    $sellerC = User::factory()->seller()->create(['location_id' => $shops['Zz Second']]);

    // Zz First accumulates two sellers' sales (2 × 480M = 960M) and beats Zz Second's single 950M seller.
    topShopsSale($shops['Zz First'], $sellerA->id, 480_000_000);
    topShopsSale($shops['Zz First'], $sellerB->id, 480_000_000);
    topShopsSale($shops['Zz Second'], $sellerC->id, 950_000_000);
    topShopsSale($shops['Zz Third'], $sellerC->id, 930_000_000);
    topShopsSale($shops['Zz Fourth'], $sellerC->id, 920_000_000);
    topShopsSale($shops['Zz Fifth'], $sellerC->id, 910_000_000);
    // Reverted sales and last month's sales don't count.
    topShopsSale($shops['Zz Fifth'], $sellerC->id, 9_950_000_000, reverted: true);
    topShopsSale($shops['Zz Fifth'], $sellerC->id, 9_950_000_000, date: now()->subMonthNoOverflow()->startOfMonth()->toDateString());

    Sanctum::actingAs(User::factory()->admin()->create());

    $top = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.sales.top_shops_month');

    expect($top)->toHaveCount(4)
        ->and(array_column($top, 'location_id'))->toBe([
            $shops['Zz First'], $shops['Zz Second'], $shops['Zz Third'], $shops['Zz Fourth'],
        ])
        ->and(array_column($top, 'rank'))->toBe([1, 2, 3, 4])
        ->and($top[0]['name'])->toStartWith('Zz First')
        ->and($top[0]['total'])->toBe('960000000.00')
        ->and($top[0])->toHaveKeys(['rank', 'location_id', 'name', 'total'])
        ->and($top[0])->not->toHaveKey('user_id');
});

it('shows the business-wide shop ranking to sellers without widening their own access', function () {
    $shopA = topShopsShop('Zz Mine');
    $shopB = topShopsShop('Zz Other');
    $other = User::factory()->seller()->create(['location_id' => $shopB]);
    $seller = User::factory()->seller()->create(['location_id' => $shopA]);
    topShopsSale($shopB, $other->id, 990_000_000);
    topShopsSale($shopA, $seller->id, 980_000_000);

    Sanctum::actingAs($seller);
    DB::statement("SELECT set_config('app.role', 'seller', false)");
    DB::statement('SELECT set_config(?, ?, false)', ['app.location_ids', json_encode([$shopA])]);

    try {
        $top = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.top_shops_month');

        expect(array_slice(array_column($top, 'location_id'), 0, 2))->toBe([$shopB, $shopA]);

        // The ranking ran as admin; the seller's own role and shop scope are back.
        expect(DB::selectOne("SELECT current_setting('app.role', true) AS v")->v)->toBe('seller')
            ->and(DB::table('sales')->where('location_id', $shopB)->count())->toBe(0);
    } finally {
        DB::unprepared('RESET app.location_ids');
    }
});

it('never includes another business\'s shops', function () {
    $b = Business::create([
        'name' => 'Top Other '.uniqid(), 'slug' => 'top-other-'.uniqid(), 'industry' => 'retail',
        'owner_name' => 'Test Owner', 'trial_ends_at' => now()->addDays(29)->toDateString(),
    ]);

    $foreignShop = null;
    BusinessContext::run($b, function () use ($b, &$foreignShop) {
        $foreignShop = topShopsShop('Zz Foreign Shop');
        $foreign = User::factory()->seller()->create([
            'location_id' => $foreignShop, 'business_id' => $b->id,
        ]);
        topShopsSale($foreignShop, $foreign->id, 9_950_000_000);
    });

    Sanctum::actingAs(User::factory()->admin()->create());

    $ids = array_column($this->getJson('/api/v1/dashboard')->assertOk()->json('data.sales.top_shops_month'), 'location_id');

    expect($ids)->not->toContain($foreignShop);
});
