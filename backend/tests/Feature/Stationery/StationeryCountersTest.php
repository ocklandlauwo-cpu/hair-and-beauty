<?php

use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/* Stationery Phase 2, P2-2: machine counter reconciliation (spec 2026-12-18-stationery-phase2-design.md). */

require_once __DIR__.'/stationery_helpers.php';

/** A copier with both counters and a B/W print service at 200 a page on it: [business, admin, shop, copier, service]. */
function ctSetup(): array
{
    [$b, $admin, $shop] = svBusiness();
    stHeaders($admin);
    $paper = svStocked($admin, $shop, 'A4 Paper', 5000, 20);
    $copier = test()->postJson('/api/v1/assets', ['location_id' => $shop, 'code' => 'PC-01', 'name' => 'Canon', 'kind' => 'photocopier',
        'purchase_date' => today()->subYear()->toDateString(), 'cost' => 1000000, 'useful_life_months' => 60,
        'has_bw_counter' => true, 'has_colour_counter' => true])->assertCreated()->json('data.id');
    $service = test()->postJson('/api/v1/services', ['name' => 'Print A4 B/W', 'activity' => 'printing', 'charge_unit' => 'page', 'price' => 200,
        'asset_id' => $copier, 'counter' => 'bw', 'materials' => [['product_id' => $paper, 'quantity' => 1, 'per_sheet' => true]]])
        ->assertCreated()->assertJsonPath('data.asset_id', $copier)->assertJsonPath('data.counter', 'bw')->json('data.id');

    return [$b, $admin, $shop, $copier, $service];
}

function ctRead(int $copier, string $date, array $body): TestResponse
{
    return test()->postJson('/api/v1/machine-readings', array_merge(['asset_id' => $copier, 'reading_date' => $date, 'counter' => 'bw'], $body));
}

it('reconciles the counter with paid pages and internal use, and values the gap', function () {
    [, , $shop, $copier, $service] = ctSetup();
    $yesterday = today()->subDay()->toDateString();

    // 600 paid sides (one duplex job counts its sides); a reverted sale does not count.
    svSale($shop, ['sale_date' => $yesterday, 'services' => [['service_id' => $service, 'quantity' => 500]]])->assertCreated();
    svSale($shop, ['sale_date' => $yesterday, 'services' => [['service_id' => $service, 'quantity' => 100, 'duplex' => true]]])->assertCreated();
    $reverted = svSale($shop, ['sale_date' => $yesterday, 'services' => [['service_id' => $service, 'quantity' => 50]]])->json('data.id');
    $this->postJson("/api/v1/sales/{$reverted}/revert", ['reason' => 'Mistake'])->assertOk();

    // Opening in the morning: open, no gap yet.
    ctRead($copier, $yesterday, ['opening' => 25000])->assertCreated()->assertJsonPath('data.figures.status', 'open');
    // Closing in the evening, with 20 internal pages: 650 − (600 + 20) = 30 unaccounted × 200.
    ctRead($copier, $yesterday, ['opening' => 25000, 'closing' => 25650, 'internal_use' => 20])->assertUnprocessable()->assertJsonValidationErrors('note');
    ctRead($copier, $yesterday, ['opening' => 25000, 'closing' => 25650, 'internal_use' => 20, 'note' => 'Office forms'])->assertCreated()
        ->assertJsonPath('data.figures.actual', 650)->assertJsonPath('data.figures.paid', 600)
        ->assertJsonPath('data.figures.accounted', 620)->assertJsonPath('data.figures.unaccounted', 30)
        ->assertJsonPath('data.figures.page_price', '200.00')->assertJsonPath('data.figures.value', '6000.00')
        ->assertJsonPath('data.figures.status', 'needs_review');

    // Within the tolerance it is fine.
    $this->putJson('/api/v1/machine-readings/tolerance', ['tolerance' => 30])->assertOk();
    $this->getJson("/api/v1/machine-readings?date={$yesterday}")->assertOk()
        ->assertJsonPath('data.machines.0.counters.0.reading.figures.status', 'ok')
        ->assertJsonPath('data.machines.0.counters.1.counter', 'colour')
        ->assertJsonPath('data.machines.0.counters.1.reading', null);
});

it('pre-fills the opening from the last closing, and asks for a note when it differs', function () {
    [, , , $copier] = ctSetup();
    $yesterday = today()->subDay()->toDateString();
    $today = today()->toDateString();
    ctRead($copier, $yesterday, ['opening' => 1000, 'closing' => 1200])->assertCreated();

    $this->getJson('/api/v1/machine-readings')->assertOk()->assertJsonPath('data.machines.0.counters.0.suggested_opening', 1200);
    ctRead($copier, $today, ['opening' => 1250])->assertUnprocessable()->assertJsonValidationErrors('note');
    ctRead($copier, $today, ['opening' => 1250, 'note' => 'Test copies after repair'])->assertCreated();
    ctRead($copier, $today, ['opening' => 1250, 'closing' => 1100, 'note' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('closing');
    ctRead($copier, $today, ['opening' => 0, 'meter_reset' => true])->assertUnprocessable()->assertJsonValidationErrors('note');
});

it('lets only the owner review, needs a note, and freezes the figures', function () {
    [$b, $admin, $shop, $copier, $service] = ctSetup();
    $yesterday = today()->subDay()->toDateString();
    $saleId = svSale($shop, ['sale_date' => $yesterday, 'services' => [['service_id' => $service, 'quantity' => 100]]])->json('data.id');
    $id = ctRead($copier, $yesterday, ['opening' => 0, 'closing' => 150])->assertJsonPath('data.figures.unaccounted', 50)->json('data.id');

    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);
    $this->postJson("/api/v1/machine-readings/{$id}/review", ['note' => 'ok'], stHeaders($seller))
        ->assertForbidden()->assertJsonPath('permission', 'counters.review');

    stHeaders($admin);
    $this->postJson("/api/v1/machine-readings/{$id}/review", [])->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->postJson("/api/v1/machine-readings/{$id}/review", ['note' => 'Test prints after the jam'])->assertOk()
        ->assertJsonPath('data.figures.status', 'reviewed')->assertJsonPath('data.figures.unaccounted', 50)
        ->assertJsonPath('data.review_note', 'Test prints after the jam');

    // Frozen: a later revert changes nothing, and the reading cannot be changed or reviewed again.
    $this->postJson("/api/v1/sales/{$saleId}/revert", ['reason' => 'Mistake'])->assertOk();
    $this->getJson("/api/v1/machine-readings?date={$yesterday}")->assertJsonPath('data.machines.0.counters.0.reading.figures.unaccounted', 50);
    ctRead($copier, $yesterday, ['opening' => 0, 'closing' => 100])->assertUnprocessable()->assertJsonValidationErrors('reading_date');
    $this->postJson("/api/v1/machine-readings/{$id}/review", ['note' => 'again'])->assertUnprocessable();
});

it('lets a seller record readings for the machines of their own shop only', function () {
    [$b, $admin] = stCreate(['start' => 'payment', 'payment' => ['billing_cycle' => 'monthly', 'amount' => 40000, 'payment_method' => 'cash', 'paid_at' => now()->toDateString()]]);
    $shops = BusinessContext::run($b, fn () => DB::table('locations')->where('type', 'shop')->orderBy('id')->pluck('id')->all());
    stHeaders($admin);
    $copier = $this->postJson('/api/v1/assets', ['location_id' => $shops[0], 'code' => 'PC-01', 'name' => 'Canon', 'kind' => 'photocopier',
        'purchase_date' => today()->toDateString(), 'cost' => 1000, 'useful_life_months' => 60, 'has_bw_counter' => true])->json('data.id');

    $here = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shops[0]]);
    $elsewhere = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shops[1]]);
    stHeaders($elsewhere);
    $this->getJson('/api/v1/machine-readings')->assertOk()->assertJsonCount(0, 'data.machines');
    ctRead($copier, today()->toDateString(), ['opening' => 10])->assertForbidden();
    stHeaders($here);
    $this->getJson('/api/v1/machine-readings')->assertOk()->assertJsonPath('data.machines.0.code', 'PC-01')->assertJsonPath('data.can_review', false);
    ctRead($copier, today()->toDateString(), ['opening' => 10])->assertCreated();
    $this->getJson('/api/v1/reports/counters')->assertForbidden();
});

it('links a service only to a counter the machine has', function () {
    [, , $shop] = ctSetup();
    $printer = $this->postJson('/api/v1/assets', ['location_id' => $shop, 'code' => 'PR-01', 'name' => 'HP', 'kind' => 'printer',
        'purchase_date' => today()->toDateString(), 'cost' => 1000, 'useful_life_months' => 60, 'has_bw_counter' => true])->json('data.id');
    $this->postJson('/api/v1/services', ['name' => 'Colour', 'activity' => 'printing', 'charge_unit' => 'page', 'price' => 500,
        'asset_id' => $printer, 'counter' => 'colour'])->assertUnprocessable()->assertJsonValidationErrors('counter');
    $this->postJson('/api/v1/services', ['name' => 'No counter', 'activity' => 'printing', 'charge_unit' => 'page', 'price' => 500,
        'asset_id' => $printer])->assertUnprocessable()->assertJsonValidationErrors('counter');
});

it('shows today\'s gap and readings to review on the dashboard, and totals them in the report', function () {
    [, , $shop, $copier, $service] = ctSetup();
    $today = today()->toDateString();
    svSale($shop, ['services' => [['service_id' => $service, 'quantity' => 100]]])->assertCreated();
    ctRead($copier, $today, ['opening' => 0, 'closing' => 140])->assertCreated();          // 40 unaccounted: needs review
    ctRead($copier, today()->subDays(2)->toDateString(), ['opening' => 0, 'closing' => 5])->assertCreated();  // 5 unaccounted: within the tolerance

    $counters = $this->getJson("/api/v1/dashboard?location_id={$shop}")->assertOk()->json('data.stationery.counters');
    expect($counters)->toBe(['today_unaccounted_pages' => 40, 'today_value' => '8000.00', 'needs_review' => 1]);

    $this->getJson('/api/v1/reports/counters?from='.today()->subDays(3)->toDateString()."&to={$today}")->assertOk()
        ->assertJsonCount(2, 'data.rows')
        ->assertJsonPath('data.totals.actual', 145)->assertJsonPath('data.totals.unaccounted', 45)
        ->assertJsonPath('data.totals.value', '9000.00')->assertJsonPath('data.totals.needs_review', 1);
});

it('keeps counters to stationery businesses', function () {
    $retailAdmin = User::factory()->admin()->create(['business_id' => 1]);
    $this->getJson('/api/v1/machine-readings', stHeaders($retailAdmin))->assertForbidden();
});

it('gives a stationery business\'s built-in Seller counters.record, and a retail Seller not', function () {
    [$b, , $shop] = svBusiness();
    $stationerySeller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);
    $retailSeller = User::factory()->seller()->create(['business_id' => 1]);

    expect(Permissions::for($stationerySeller))->toContain('counters.record')->not->toContain('counters.review')
        ->and(Permissions::for($retailSeller))->not->toContain('counters.record');
});

it('lets a seller record today only, keeps every correction, and flags large internal use', function () {
    [$b, $admin, $shop, $copier, $service] = ctSetup();
    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);
    $today = today()->toDateString();
    stHeaders($seller);

    ctRead($copier, today()->subDay()->toDateString(), ['opening' => 100])->assertForbidden();
    $id = ctRead($copier, $today, ['opening' => 100])->assertCreated()->assertJsonPath('data.edits', 0)->json('data.id');
    ctRead($copier, $today, ['opening' => 100, 'closing' => 300])->assertCreated()->assertJsonPath('data.edits', 1);
    // Lowering the closing later is allowed but stays on record.
    ctRead($copier, $today, ['opening' => 100, 'closing' => 250])->assertCreated()->assertJsonPath('data.edits', 2);
    $this->getJson("/api/v1/machine-readings/{$id}/edits")->assertForbidden();

    stHeaders($admin);
    $edits = $this->getJson("/api/v1/machine-readings/{$id}/edits")->assertOk()->json('data');
    expect($edits)->toHaveCount(2)
        ->and($edits[0]['before']['closing'])->toBe(300)->and($edits[0]['after']['closing'])->toBe(250)
        ->and($edits[1]['before']['closing'])->toBeNull();
    expect(BusinessContext::run($b, fn () => DB::table('machine_reading_edits')->count()))->toBe(2);

    // 150 printed, 1 paid: claiming 149 internal pages balances the totals, but the owner still reviews it.
    svSale($shop, ['services' => [['service_id' => $service, 'quantity' => 1]]])->assertCreated();
    ctRead($copier, $today, ['opening' => 100, 'closing' => 250, 'internal_use' => 149, 'note' => 'Internal'])->assertCreated()
        ->assertJsonPath('data.figures.unaccounted', 0)->assertJsonPath('data.figures.status', 'needs_review');
    ctRead($copier, $today, ['opening' => 100, 'closing' => 250, 'internal_use' => 5, 'note' => 'Internal'])->assertCreated()
        ->assertJsonPath('data.figures.unaccounted', 144)->assertJsonPath('data.figures.status', 'needs_review');
});
