<?php

use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/* Stationery Phase 2, P2-3: wastage approved by the owner (spec 2026-12-18-stationery-phase2-design.md). */

require_once __DIR__.'/stationery_helpers.php';

/** A shop with 100 pouches at 250 and 1000 sheets at 20, and a seller: [business, admin, shop, pouch, paper, seller]. */
function wsSetup(): array
{
    [$b, $admin, $shop] = svBusiness();
    $pouch = svStocked($admin, $shop, 'A4 Pouch', 100, 250);
    $paper = svStocked($admin, $shop, 'A4 Paper', 1000, 20);
    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);

    return [$b, $admin, $shop, $pouch, $paper, $seller];
}

function wsRecord(array $lines, array $over = []): TestResponse
{
    return test()->postJson('/api/v1/wastage', array_merge([
        'entry_date' => today()->toDateString(), 'reason' => 'damaged_pouch', 'lines' => $lines,
    ], $over));
}

function wsPnl(): array
{
    $today = today()->toDateString();

    return test()->getJson("/api/v1/reports/pnl?from={$today}&to={$today}")->assertOk()->json('data');
}

it('keeps a recorded entry pending without touching stock; approval takes it once at average cost', function () {
    [$b, $admin, $shop, $pouch, $paper, $seller] = wsSetup();
    stHeaders($seller);
    $id = wsRecord([['product_id' => $pouch, 'quantity' => 3], ['product_id' => $paper, 'quantity' => 10]], ['note' => 'Jammed laminator'])
        ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.location_id', $shop)
        ->assertJsonPath('data.total_cost', null)->json('data.id');
    expect(svStock($b, $pouch))->toBe(100.0)->and(svStock($b, $paper))->toBe(1000.0);

    // A seller cannot decide.
    $this->postJson("/api/v1/wastage/{$id}/approve")->assertForbidden()->assertJsonPath('permission', 'wastage.approve');

    stHeaders($admin);
    $this->postJson("/api/v1/wastage/{$id}/approve")->assertOk()
        ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.total_cost', '950.00');  // 3 × 250 + 10 × 20
    expect(svStock($b, $pouch))->toBe(97.0)->and(svStock($b, $paper))->toBe(990.0);
    $this->postJson("/api/v1/wastage/{$id}/approve")->assertUnprocessable()->assertJsonValidationErrors('status');
    expect(svStock($b, $pouch))->toBe(97.0);

    // The P&L shows it as its own cost, below expenses.
    $pnl = wsPnl();
    expect($pnl['wastage'])->toBe('950.00')->and($pnl['net_profit'])->toBe(bcsub(bcsub($pnl['gross_profit'], $pnl['expenses'], 2), '950.00', 2));
});

it('rejects with a note and never touches stock; reverses an approval and gives the stock back', function () {
    [$b, $admin, , $pouch] = wsSetup();
    stHeaders($admin);
    $shop = BusinessContext::run($b, fn () => DB::table('locations')->where('type', 'shop')->value('id'));
    $rejected = wsRecord([['product_id' => $pouch, 'quantity' => 5]], ['location_id' => $shop])->json('data.id');
    $this->postJson("/api/v1/wastage/{$rejected}/reject")->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->postJson("/api/v1/wastage/{$rejected}/reject", ['note' => 'Not wasted, found in the drawer'])->assertOk()->assertJsonPath('data.status', 'rejected');
    $this->postJson("/api/v1/wastage/{$rejected}/approve")->assertUnprocessable();
    expect(svStock($b, $pouch))->toBe(100.0);

    $approved = wsRecord([['product_id' => $pouch, 'quantity' => 4]], ['location_id' => $shop])->json('data.id');
    $this->postJson("/api/v1/wastage/{$approved}/approve")->assertOk();
    expect(svStock($b, $pouch))->toBe(96.0)->and(wsPnl()['wastage'])->toBe('1000.00');
    $this->postJson("/api/v1/wastage/{$approved}/reverse")->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->postJson("/api/v1/wastage/{$approved}/reverse", ['note' => 'Approved by mistake'])->assertOk()->assertJsonPath('data.status', 'reversed');
    expect(svStock($b, $pouch))->toBe(100.0)->and(wsPnl()['wastage'])->toBe('0.00');
    $this->postJson("/api/v1/wastage/{$approved}/reverse", ['note' => 'again'])->assertUnprocessable();
    $types = BusinessContext::run($b, fn () => DB::table('stock_movements')->where('reference_type', 'wastage')->orderBy('id')->pluck('movement_type')->all());
    expect($types)->toBe(['wastage', 'wastage_revert']);
});

it('keeps a seller to their own shop, without costs, and checks the entry', function () {
    [$b, $admin, $shop, $pouch, , $seller] = wsSetup();
    stHeaders($admin);
    $adminEntry = wsRecord([['product_id' => $pouch, 'quantity' => 1]], ['location_id' => $shop])->json('data.id');
    $this->postJson("/api/v1/wastage/{$adminEntry}/approve")->assertOk();

    stHeaders($seller);
    $this->getJson('/api/v1/wastage')->assertOk()->assertJsonPath('data.0.id', $adminEntry)
        ->assertJsonPath('data.0.total_cost', null)->assertJsonPath('data.0.lines.0.unit_cost', null);
    $this->getJson('/api/v1/reports/wastage')->assertForbidden();
    wsRecord([['product_id' => $pouch, 'quantity' => 1]], ['reason' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('note');
    wsRecord([['product_id' => $pouch, 'quantity' => 0.5]])->assertUnprocessable()->assertJsonValidationErrors('lines.0.quantity');
    wsRecord([['product_id' => $pouch, 'quantity' => 1]], ['entry_date' => today()->addDay()->toDateString()])->assertUnprocessable();
});

it('counts approved wastage pages on the machine counter, not pending or reversed ones', function () {
    [, $admin, $shop, , $paper] = wsSetup();
    stHeaders($admin);
    $copier = $this->postJson('/api/v1/assets', ['location_id' => $shop, 'code' => 'PC-01', 'name' => 'Canon', 'kind' => 'photocopier',
        'purchase_date' => today()->toDateString(), 'cost' => 1000, 'useful_life_months' => 60, 'has_bw_counter' => true])->json('data.id');
    $this->postJson('/api/v1/machine-readings', ['asset_id' => $copier, 'reading_date' => today()->toDateString(), 'counter' => 'bw',
        'opening' => 0, 'closing' => 30])->assertCreated()->assertJsonPath('data.figures.unaccounted', 30);

    $id = wsRecord([['product_id' => $paper, 'quantity' => 25]], ['location_id' => $shop, 'reason' => 'paper_jam', 'asset_id' => $copier, 'counter' => 'bw', 'pages' => 25])
        ->assertCreated()->json('data.id');
    $sheet = fn () => $this->getJson('/api/v1/machine-readings')->json('data.machines.0.counters.0.reading.figures');
    expect($sheet()['wastage'])->toBe(0);
    $this->postJson("/api/v1/wastage/{$id}/approve")->assertOk();
    expect($sheet())->toMatchArray(['wastage' => 25, 'unaccounted' => 5, 'status' => 'ok']);
    $this->postJson("/api/v1/wastage/{$id}/reverse", ['note' => 'Mistake'])->assertOk();
    expect($sheet()['wastage'])->toBe(0);

    // A counter the machine does not have is refused.
    wsRecord([['product_id' => $paper, 'quantity' => 1]], ['location_id' => $shop, 'asset_id' => $copier, 'counter' => 'colour', 'pages' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('asset_id');
});

it('reports approved wastage by reason, material, employee and machine, and shows it on the dashboard', function () {
    [, $admin, $shop, $pouch, $paper, $seller] = wsSetup();
    stHeaders($admin);
    $a = wsRecord([['product_id' => $pouch, 'quantity' => 2]], ['location_id' => $shop, 'responsible_user_id' => $seller->id])->json('data.id');
    $c = wsRecord([['product_id' => $paper, 'quantity' => 50]], ['location_id' => $shop, 'reason' => 'test_print'])->json('data.id');
    wsRecord([['product_id' => $paper, 'quantity' => 5]], ['location_id' => $shop, 'reason' => 'test_print']);  // stays pending
    $this->postJson("/api/v1/wastage/{$a}/approve")->assertOk();
    $this->postJson("/api/v1/wastage/{$c}/approve")->assertOk();

    $report = $this->getJson('/api/v1/reports/wastage')->assertOk()->json('data');
    expect($report['total_cost'])->toBe('1500.00')->and($report['entries'])->toBe(2)
        ->and($report['by_reason'][0])->toBe(['label' => 'Test print', 'entries' => 1, 'cost' => '1000.00'])
        ->and($report['by_material'][1])->toMatchArray(['quantity' => '2.000', 'cost' => '500.00'])
        ->and(collect($report['by_employee'])->firstWhere('label', $seller->name)['cost'])->toBe('500.00');

    $wastage = $this->getJson("/api/v1/dashboard?location_id={$shop}")->assertOk()->json('data.stationery.wastage');
    expect($wastage)->toBe(['pending' => 1, 'this_month_cost' => '1500.00']);
});

it('gives stationery Sellers and Store Keepers wastage.record, approval to admins only', function () {
    [$b, , $shop, , , $seller] = wsSetup();
    $keeper = User::factory()->storeKeeper()->create(['business_id' => $b->id, 'location_id' => $shop]);
    $retailSeller = User::factory()->seller()->create(['business_id' => 1]);

    expect(Permissions::for($seller))->toContain('wastage.record')->not->toContain('wastage.approve')
        ->and(Permissions::for($keeper))->toContain('wastage.record')
        ->and(Permissions::for($retailSeller))->not->toContain('wastage.record');
    $this->getJson('/api/v1/wastage', stHeaders(User::factory()->admin()->create(['business_id' => 1])))->assertForbidden();
});
