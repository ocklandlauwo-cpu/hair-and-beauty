<?php

use App\Models\User;
use App\Support\Subscription\Entitlements;
use Illuminate\Support\Facades\DB;

/* Stationery Phase 3, P3-2: the purchase forecast counts what is used up (spec 2026-12-24-stationery-phase3-design.md). */

require_once __DIR__.'/stationery_helpers.php';

it('counts sales, service materials and approved wastage, and buys in whole packs', function () {
    [$b, $admin, $shop] = svBusiness();
    DB::table('businesses')->where('id', $b->id)->update(['modules' => json_encode(['customers'])]);
    Entitlements::forget($b->fresh());
    stHeaders($admin);
    $cat = $this->postJson('/api/v1/categories', ['name' => 'Paper'])->json('data.id');
    $paper = $this->postJson('/api/v1/products', ['category_id' => $cat, 'name' => 'A4 Paper', 'unit' => 'sheet', 'wholesale_price' => 25, 'retail_price' => 25,
        'wholesale_threshold' => 100000, 'pack_name' => 'Ream', 'pack_size' => 500, 'pack_price' => 12000])->json('data.id');
    $this->postJson('/api/v1/purchases', ['purchase_date' => today()->toDateString(), 'location_id' => $shop,
        'items' => [['product_id' => $paper, 'quantity' => 400, 'unit_cost' => 20]]])->assertCreated();
    $print = $this->postJson('/api/v1/services', ['name' => 'Print', 'activity' => 'printing', 'charge_unit' => 'page', 'price' => 200,
        'materials' => [['product_id' => $paper, 'quantity' => 1, 'per_sheet' => true]]])->json('data.id');

    // 90 days: 90 sheets sold, 180 used by printing (plus 30 reverted), 90 wasted (plus 20 pending, not counted).
    $sale = fn (array $body) => $this->postJson('/api/v1/sales', array_merge(['location_id' => $shop, 'payment_method' => 'cash', 'sale_date' => today()->toDateString()], $body));
    $sale(['items' => [['product_id' => $paper, 'quantity' => 90]]])->assertCreated();
    $sale(['services' => [['service_id' => $print, 'quantity' => 180]]])->assertCreated();
    $reverted = $sale(['services' => [['service_id' => $print, 'quantity' => 30]]])->json('data.id');
    $this->postJson("/api/v1/sales/{$reverted}/revert", ['reason' => 'Entered by mistake'])->assertOk();
    $w = $this->postJson('/api/v1/wastage', ['location_id' => $shop, 'entry_date' => today()->toDateString(), 'reason' => 'paper_jam', 'lines' => [['product_id' => $paper, 'quantity' => 90]]])->json('data.id');
    $this->postJson("/api/v1/wastage/{$w}/approve")->assertOk();
    $this->postJson('/api/v1/wastage', ['location_id' => $shop, 'entry_date' => today()->toDateString(), 'reason' => 'paper_jam', 'lines' => [['product_id' => $paper, 'quantity' => 20]]])->assertCreated();

    $row = collect($this->getJson("/api/v1/purchases/forecast?location_id={$shop}&months=2")->assertOk()->json('data'))
        ->firstWhere('product_id', $paper);
    // Daily use 1 + 2 + 1 = 4; stock 400 − 360 = 40, 10 days left; 2 months need 240, so 200 more,
    // rounded up to 1 ream (500 sheets).
    expect($row)->toMatchArray([
        'avg_daily_sales' => '1.00', 'daily_services' => '2.00', 'daily_wastage' => '1.00', 'avg_daily_use' => '4.00',
        'days_left' => 10, 'projected_need' => 240, 'pack_name' => 'Ream', 'pack_size' => 500, 'packs_to_buy' => 1,
        'suggested_purchase_qty' => 500,
    ])->and((float) $row['current_stock'])->toBe(40.0)->and($row)->not->toHaveKey('avg_daily_raw');
});

it('leaves the retail forecast as it was', function () {
    stHeaders(User::factory()->admin()->create(['business_id' => 1]));
    $shop = DB::table('locations')->where('business_id', 1)->where('type', 'shop')->where('is_active', true)->value('id');
    $cat = $this->postJson('/api/v1/categories', ['name' => 'Forecast '.uniqid()])->json('data.id');
    $id = $this->postJson('/api/v1/products', ['category_id' => $cat, 'name' => 'Forecast product '.uniqid(), 'wholesale_price' => 1, 'retail_price' => 1])
        ->assertCreated()->json('data.id');
    $rows = $this->getJson("/api/v1/purchases/forecast?location_id={$shop}&months=2")->assertOk()->json('data');
    $row = collect($rows)->firstWhere('product_id', $id);
    expect($row)->not->toBeNull()
        ->and(array_keys($row))->toBe(['product_id', 'product_name', 'measure', 'category_name', 'latest_cost', 'avg_daily_sales', 'current_stock', 'projected_need', 'suggested_purchase_qty']);
});
