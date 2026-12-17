<?php

use App\Models\Business;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;

/** A fresh retail business with three named shops, a seller in two of them, and three products. */
function legacyBusiness(): array
{
    $b = Business::create([
        'name' => 'Legacy Biz', 'slug' => 'legacy-'.uniqid(), 'industry' => 'beauty', 'owner_name' => 'O',
        'is_active' => true, 'modules' => [], 'business_type' => 'retail',
        'plan_id' => Plan::where('code', 'business')->value('id'), 'trial_ends_at' => now()->addDays(20)->toDateString(),
    ])->refresh();

    return BusinessContext::run($b, function () use ($b) {
        \App\Support\BusinessDefaults::seed('retail');
        Location::create(['name' => 'Central Store', 'type' => 'store']);
        $goba = Location::create(['name' => 'SHOP GOBA', 'type' => 'shop']);
        $mawa = Location::create(['name' => 'Shop Mawasiliano', 'type' => 'shop']);
        $keko = Location::create(['name' => 'KEKO', 'type' => 'shop']);
        $admin = User::factory()->admin()->create(['business_id' => $b->id]);
        $sellerGoba = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $goba->id]);
        $sellerMawa = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $mawa->id]);
        $catId = DB::table('categories')->insertGetId(['business_id' => $b->id, 'name' => 'LegacyCat', 'created_at' => now(), 'updated_at' => now()]);
        $p = fn (string $name) => Product::create(['category_id' => $catId, 'name' => $name, 'wholesale_price' => 1, 'retail_price' => 1, 'wholesale_threshold' => 12]);

        return [
            'b' => $b, 'goba' => $goba, 'mawa' => $mawa, 'keko' => $keko, 'admin' => $admin,
            'sellerGoba' => $sellerGoba, 'sellerMawa' => $sellerMawa,
            'wig' => $p('legacy wig one'), 'oil' => $p("Mama's Oil"), 'shea' => $p('Shea Butter'),
        ];
    });
}

function legacyArgs(Business $b, array $extra = []): array
{
    return [
        '--business' => $b->slug,
        '--file' => base_path('tests/fixtures/legacy/tbl_sell_products.sql'),
        '--items-file' => base_path('tests/fixtures/legacy/items.sql'),
        '--legacy-shop' => 3,
        '--map' => ['4=GOBA', '6=MAWASILIANO', '7=KEKO'],
        ...$extra,
    ];
}

function legacySales(Business $b): \Illuminate\Support\Collection
{
    return BusinessContext::run($b, fn () => DB::table('sales')->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
        ->where('sales.business_id', $b->id)
        ->orderBy('sales.sale_date')
        ->get(['sales.location_id', 'sales.sold_by', 'sales.payment_method', 'sales.total_amount', 'sales.sale_date',
            'sale_items.product_id', 'sale_items.quantity', 'sale_items.unit_price', 'sale_items.unit_cost', 'sale_items.price_tier']));
}

it('dry run reports what would be imported and writes nothing', function () {
    $f = legacyBusiness();

    $this->artisan('sales:import-legacy', legacyArgs($f['b']))
        ->expectsOutputToContain('DRY RUN')
        ->expectsOutputToContain('Lines to import: 3')
        ->expectsOutputToContain('Not In New System')
        ->assertSuccessful();

    expect(legacySales($f['b']))->toHaveCount(0);
    expect($f['b']->refresh()->settings['legacy_sales_import'] ?? null)->toBeNull();
});

it('commit imports matched lines as history: prices, shops, sellers, no stock movement', function () {
    $f = legacyBusiness();
    $movementsBefore = BusinessContext::run($f['b'], fn () => DB::table('stock_movements')->count());

    $this->artisan('sales:import-legacy', legacyArgs($f['b'], ['--commit' => true]))
        ->expectsOutputToContain('Imported 3 sales')
        ->assertSuccessful();

    $rows = legacySales($f['b']);
    expect($rows)->toHaveCount(3);

    // Row 1: GOBA, 25 x (200 + 2500/25 = 300) = 7,500, sold by the GOBA seller.
    $wig = $rows->firstWhere('product_id', $f['wig']->id);
    expect((int) $wig->location_id)->toBe($f['goba']->id)
        ->and((int) $wig->sold_by)->toBe($f['sellerGoba']->id)
        ->and((float) $wig->quantity)->toBe(25.0)
        ->and((float) $wig->unit_price)->toBe(300.0)
        ->and((float) $wig->unit_cost)->toBe(200.0)
        ->and((float) $wig->total_amount)->toBe(7500.0)
        ->and($wig->payment_method)->toBe('cash')
        ->and($wig->price_tier)->toBe('retail')
        ->and(substr((string) $wig->sale_date, 0, 10))->toBe('2025-05-27');

    // Row 2: MAWASILIANO, unit price 500 + 545.454/2 = 772.73 (rounded); total = 2 x 772.73 = 1,545.46 (matches its line).
    $oil = $rows->firstWhere('product_id', $f['oil']->id);
    expect((int) $oil->location_id)->toBe($f['mawa']->id)
        ->and((float) $oil->unit_price)->toBe(772.73)
        ->and((float) $oil->total_amount)->toBe(1545.46);

    // Row 3: KEKO has no seller: recorded under the first active admin.
    $shea = $rows->firstWhere('product_id', $f['shea']->id);
    expect((int) $shea->location_id)->toBe($f['keko']->id)
        ->and((int) $shea->sold_by)->toBe($f['admin']->id)
        ->and((float) $shea->unit_price)->toBe(1200.0);

    expect(BusinessContext::run($f['b'], fn () => DB::table('stock_movements')->count()))->toBe($movementsBefore);
    expect($f['b']->refresh()->settings['legacy_sales_import']['sales'])->toBe(3);
});

it('refuses to import twice', function () {
    $f = legacyBusiness();
    $this->artisan('sales:import-legacy', legacyArgs($f['b'], ['--commit' => true]))->assertSuccessful();

    $this->artisan('sales:import-legacy', legacyArgs($f['b'], ['--commit' => true]))
        ->expectsOutputToContain('already imported')
        ->assertFailed();
    expect(legacySales($f['b']))->toHaveCount(3);
});

it('stops before writing when a shop name does not match exactly one shop', function () {
    $f = legacyBusiness();
    $this->artisan('sales:import-legacy', legacyArgs($f['b'], ['--map' => ['4=NOWHERE'], '--commit' => true]))
        ->expectsOutputToContain('NOWHERE')
        ->assertFailed();
    expect(legacySales($f['b']))->toHaveCount(0);
});

it('reverting an imported sale gives back no stock, since it took none', function () {
    $f = legacyBusiness();
    $this->artisan('sales:import-legacy', legacyArgs($f['b'], ['--commit' => true]))->assertSuccessful();
    $saleId = BusinessContext::run($f['b'], fn () => DB::table('sales')->where('business_id', $f['b']->id)->orderBy('id')->value('id'));
    $movementsBefore = BusinessContext::run($f['b'], fn () => DB::table('stock_movements')->count());

    \Laravel\Sanctum\Sanctum::actingAs($f['admin']);
    $this->postJson("/api/v1/sales/{$saleId}/revert", ['reason' => 'Imported by mistake'])->assertOk()
        ->assertJsonPath('data.is_reverted', true);

    expect(BusinessContext::run($f['b'], fn () => DB::table('stock_movements')->count()))->toBe($movementsBefore);
});
