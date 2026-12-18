<?php

use App\Models\User;
use App\Services\ReportService;
use App\Support\BusinessContext;

/* Stationery stage 4: dashboard split, services by activity, material use, reports (spec 2026-12-18). */

require_once __DIR__.'/stationery_helpers.php';

/** A stationery business with one pen sale and one lamination sale of 3 today: [business, admin, shop, pouch id, sale ids]. */
function sdSetup(): array
{
    [$b, $admin, $shop] = svBusiness();
    $pouch = svStocked($admin, $shop, 'A4 Pouch', 20, 250);
    $pen = svStocked($admin, $shop, 'Pen', 10, 300, 500);
    $service = test()->postJson('/api/v1/services', ['name' => 'Lamination A4', 'activity' => 'lamination', 'charge_unit' => 'piece', 'price' => 1000,
        'materials' => [['product_id' => $pouch, 'quantity' => 1]]], stHeaders($admin))->json('data.id');
    $saleIds = [
        svSale($shop, ['items' => [['product_id' => $pen, 'quantity' => 2]]])->assertCreated()->json('data.id'),
        svSale($shop, ['services' => [['service_id' => $service, 'quantity' => 3]]])->assertCreated()->json('data.id'),
    ];

    return [$b, $admin, $shop, $pouch, $saleIds];
}

it('splits the stationery dashboard into products and services, with services by activity', function () {
    [, $admin, $shop] = sdSetup();

    $data = $this->getJson("/api/v1/dashboard?location_id={$shop}", stHeaders($admin))->assertOk()->json('data');
    expect($data['stationery']['today'])->toBe(['products' => '1000.00', 'services' => '3000.00'])
        ->and($data['stationery']['this_month'])->toBe(['products' => '1000.00', 'services' => '3000.00'])
        ->and($data['stationery']['services_by_activity_month'])->toBe([
            ['activity' => 'lamination', 'label' => 'Lamination', 'lines' => 1, 'revenue' => '3000.00', 'profit' => '2250.00'],
        ])
        // Profit: pens 2 × (500 − 300) + lamination 3 × (1,000 − 250), in the total and by shop.
        ->and($data['profit']['today'])->toBe('2650.00')
        ->and(collect($data['profit']['today_by_shop'])->firstWhere('location_id', $shop)['total'])->toBe('2650.00')
        ->and(collect($data['profit']['this_month_by_shop'])->firstWhere('location_id', $shop)['total'])->toBe('2650.00');
});

it('adds no stationery block to a retail dashboard', function () {
    $admin = User::factory()->admin()->create(['business_id' => 1]);
    $data = $this->getJson('/api/v1/dashboard', stHeaders($admin))->assertOk()->json('data');
    expect($data)->not->toHaveKey('stationery');
});

it('reports the materials each service used, leaving out reverted sales', function () {
    [, $admin, $shop, $pouch, [, $laminationSale]] = sdSetup();
    stHeaders($admin);
    $today = now()->toDateString();

    $this->getJson("/api/v1/reports/material-use?from={$today}&to={$today}")->assertOk()
        ->assertJsonPath('data.rows.0.service_name', 'Lamination A4')
        ->assertJsonPath('data.rows.0.product_id', $pouch)
        ->assertJsonPath('data.rows.0.quantity', '3.000')
        ->assertJsonPath('data.rows.0.cost', '750.00')
        ->assertJsonPath('data.by_product.0.quantity', '3.000')
        ->assertJsonPath('data.total_cost', '750.00');

    $this->postJson("/api/v1/sales/{$laminationSale}/revert", ['reason' => 'Mistake'])->assertOk();
    $this->getJson("/api/v1/reports/material-use?from={$today}&to={$today}")->assertOk()
        ->assertJsonCount(0, 'data.rows')->assertJsonPath('data.total_cost', '0.00');
});

it('keeps the material-use report from a seller', function () {
    [$b, , $shop] = svBusiness();
    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);
    $this->getJson('/api/v1/reports/material-use', stHeaders($seller))->assertForbidden()->assertJsonPath('permission', 'reports.sales');
});

it('includes services in the weekly and monthly report figures', function () {
    [$b] = sdSetup();
    $today = now()->toDateString();
    $data = BusinessContext::run($b, fn () => app(ReportService::class)->gatherData($today, $today, 'weekly'));

    expect((float) $data['totals']['revenue'])->toBe(4000.0)      // pens 1,000 + lamination 3,000
        ->and((float) $data['totals']['cogs'])->toBe(1350.0)       // pens 600 + pouches 750
        ->and((float) $data['totals']['gross_profit'])->toBe(2650.0)
        ->and((int) $data['totals']['sale_count'])->toBe(2);
});
