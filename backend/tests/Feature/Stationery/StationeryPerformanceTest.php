<?php

use App\Models\Role;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Subscription\Entitlements;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/* Stationery Phase 3, P3-3: employee performance, owner only (spec 2026-12-24-stationery-phase3-design.md). */

require_once __DIR__.'/stationery_helpers.php';

it('reports each employee\'s sales, service jobs, orders, wastage, counter gaps and attendance', function () {
    [$b, $admin, $shop] = svBusiness();
    DB::table('businesses')->where('id', $b->id)->update(['modules' => json_encode(['customers', 'attendance'])]);
    Entitlements::forget($b->fresh());
    stHeaders($admin);
    $pen = svStocked($admin, $shop, 'Pen', 100, 300, 500);
    $print = $this->postJson('/api/v1/services', ['name' => 'Print', 'activity' => 'printing', 'charge_unit' => 'page', 'price' => 200])->json('data.id');
    $copier = $this->postJson('/api/v1/assets', ['location_id' => $shop, 'code' => 'PC-01', 'name' => 'Canon', 'kind' => 'photocopier',
        'purchase_date' => today()->toDateString(), 'cost' => 1000, 'useful_life_months' => 60, 'has_bw_counter' => true])->json('data.id');
    // The print service clicks the copier's B/W counter: Asha's 10 paid pages are accounted.
    $this->putJson("/api/v1/services/{$print}", ['asset_id' => $copier, 'counter' => 'bw'])->assertOk();
    $client = $this->postJson('/api/v1/clients', ['name' => 'School', 'location_id' => $shop])->json('data.id');
    $asha = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop, 'name' => 'Asha']);
    $baraka = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop, 'name' => 'Baraka']);

    // Asha: two counter sales (one with 10 printed pages), completes an order, records a reading 40 pages short.
    stHeaders($asha);
    svSale($shop, ['items' => [['product_id' => $pen, 'quantity' => 1]]])->assertCreated();
    svSale($shop, ['items' => [['product_id' => $pen, 'quantity' => 1]], 'services' => [['service_id' => $print, 'quantity' => 10]]])->assertCreated();
    $order = $this->postJson('/api/v1/orders', ['client_id' => $client, 'items' => [['product_id' => $pen, 'quantity' => 4]]])->json('data.id');
    $this->postJson("/api/v1/orders/{$order}/confirm")->assertOk();
    $this->postJson("/api/v1/orders/{$order}/complete")->assertOk();
    $this->postJson('/api/v1/machine-readings', ['asset_id' => $copier, 'reading_date' => today()->toDateString(), 'counter' => 'bw', 'opening' => 0, 'closing' => 50])
        ->assertCreated();

    // Baraka: assigned one order now done and one late; responsible for approved wastage of 2 pens.
    stHeaders($admin);
    $done = $this->postJson('/api/v1/orders', ['client_id' => $client, 'assigned_user_id' => $baraka->id, 'items' => [['product_id' => $pen, 'quantity' => 2]]])->json('data.id');
    $this->postJson("/api/v1/orders/{$done}/confirm")->assertOk();
    $this->postJson("/api/v1/orders/{$done}/complete")->assertOk();
    $late = $this->postJson('/api/v1/orders', ['client_id' => $client, 'assigned_user_id' => $baraka->id, 'due_date' => today()->subDay()->toDateString(),
        'items' => [['product_id' => $pen, 'quantity' => 1]]])->json('data.id');
    $this->postJson("/api/v1/orders/{$late}/confirm")->assertOk();
    $w = $this->postJson('/api/v1/wastage', ['location_id' => $shop, 'entry_date' => today()->toDateString(), 'reason' => 'other', 'note' => 'Broken',
        'responsible_user_id' => $baraka->id, 'lines' => [['product_id' => $pen, 'quantity' => 2]]])->json('data.id');
    $this->postJson("/api/v1/wastage/{$w}/approve")->assertOk();

    // Asha clocked in at 08:00 and out at 16:30 (East Africa time) today.
    $day = Carbon::now('Africa/Dar_es_Salaam')->startOfDay();
    BusinessContext::run($b, fn () => DB::table('attendance')->insert([
        ['user_id' => $asha->id, 'location_id' => $shop, 'action' => 'clock_in', 'latitude' => 0, 'longitude' => 0, 'is_within_geofence' => true, 'recorded_at' => $day->copy()->setTime(8, 0)->utc()],
        ['user_id' => $asha->id, 'location_id' => $shop, 'action' => 'clock_out', 'latitude' => 0, 'longitude' => 0, 'is_within_geofence' => true, 'recorded_at' => $day->copy()->setTime(16, 30)->utc()],
    ]));

    $data = $this->getJson("/api/v1/reports/performance?location_id={$shop}")->assertOk()->json('data');
    $row = fn (string $name) => collect($data['rows'])->firstWhere('name', $name);
    expect($row('Asha'))->toMatchArray([
        'sales_count' => 2, 'sales_value' => '3000.00', 'service_lines' => 1,   // 500 + (500 + 10 pages × 200)
        'service_units' => 10,
        'orders_completed' => 1, 'orders_value' => '2000.00', 'readings' => 1, 'unaccounted_pages' => 40,
        'days_present' => 1, 'hours' => '8.5', 'wastage_entries' => 0,
    ])->and($row('Baraka'))->toMatchArray([
        'sales_count' => 0, 'assigned_done' => 1, 'assigned_late' => 1, 'wastage_entries' => 1, 'wastage_cost' => '600.00',
    ])->and($data['totals'])->toMatchArray(['sales_count' => 2, 'orders_completed' => 2, 'unaccounted_pages' => 40]);

    // Another period: nothing.
    $tomorrow = today()->addDay()->toDateString();
    $later = $this->getJson("/api/v1/reports/performance?from={$tomorrow}&to={$tomorrow}")->assertOk()->json('data');
    expect(collect($later['rows'])->firstWhere('name', 'Asha'))->toMatchArray(['sales_count' => 0, 'days_present' => 0, 'readings' => 0]);
});

it('is for the owner only, and for stationery', function () {
    [$b, , $shop] = svBusiness();
    $this->getJson('/api/v1/reports/performance', stHeaders(User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop])))
        ->assertForbidden()->assertJsonPath('permission', 'reports.sales');
    $this->getJson('/api/v1/reports/performance', stHeaders(User::factory()->admin()->create(['business_id' => 1])))->assertForbidden();
});

it('leaves attendance out without attendance.view_all, or when the business has attendance off', function () {
    [$b, $admin, $shop] = svBusiness();
    DB::table('businesses')->where('id', $b->id)->update(['modules' => json_encode(['attendance'])]);
    Entitlements::forget($b->fresh());
    $role = BusinessContext::run($b, fn () => Role::create(['name' => 'Reports '.uniqid(), 'base_role' => 'admin', 'permissions' => ['reports.sales'], 'is_builtin' => false]));
    $reports = User::factory()->admin()->create(['business_id' => $b->id, 'role_id' => $role->id]);
    $data = $this->getJson('/api/v1/reports/performance', stHeaders($reports))->assertOk()->json('data');
    expect($data['attendance'])->toBeFalse()->and($data['rows'][0]['days_present'])->toBeNull()->and($data['totals']['hours'])->toBeNull();

    expect($this->getJson('/api/v1/reports/performance', stHeaders($admin))->json('data.attendance'))->toBeTrue();
    DB::table('businesses')->where('id', $b->id)->update(['modules' => json_encode([])]);
    Entitlements::forget($b->fresh());
    expect($this->getJson('/api/v1/reports/performance', stHeaders($admin))->json('data.attendance'))->toBeFalse();
});
