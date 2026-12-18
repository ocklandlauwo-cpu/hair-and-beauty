<?php

use App\Models\Role;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;

/* Stationery Phase 2, P2-1: equipment register (spec 2026-12-18-stationery-phase2-design.md). */

require_once __DIR__.'/stationery_helpers.php';

function eqAsset(int $shop, array $over = []): int
{
    return test()->postJson('/api/v1/assets', array_merge([
        'location_id' => $shop, 'code' => 'PC-'.uniqid(), 'name' => 'Canon IR 2520', 'kind' => 'photocopier',
        'purchase_date' => today()->subMonths(10)->toDateString(), 'cost' => 1200000, 'residual_value' => 200000,
        'useful_life_months' => 50, 'has_bw_counter' => true,
    ], $over))->assertCreated()->json('data.id');
}

it('depreciates straight line by the month, down to the residual value, and stops on retirement', function () {
    [, $admin, $shop] = svBusiness();
    stHeaders($admin);

    // 10 of 50 months: 1,000,000 × 10 ÷ 50 = 200,000 off.
    $id = eqAsset($shop);
    $this->getJson("/api/v1/assets/{$id}")->assertOk()->assertJsonPath('data.book_value', '1000000.00')
        ->assertJsonPath('data.kind_label', 'Photocopier');

    // Past its useful life: the residual value, never less.
    $old = eqAsset($shop, ['purchase_date' => today()->subMonths(70)->toDateString()]);
    $this->getJson("/api/v1/assets/{$old}")->assertJsonPath('data.book_value', '200000.00');

    // Retired 4 months after purchase: frozen at 4 months (1,000,000 × 4 ÷ 50 = 80,000 off).
    $retired = eqAsset($shop);
    $this->putJson("/api/v1/assets/{$retired}", ['status' => 'retired', 'retired_on' => today()->subMonths(6)->toDateString()])
        ->assertOk()->assertJsonPath('data.book_value', '1120000.00')->assertJsonPath('data.retired_on', today()->subMonths(6)->toDateString());
    $this->putJson("/api/v1/assets/{$retired}", ['status' => 'in_use'])->assertOk()->assertJsonPath('data.retired_on', null);

    // A residual above the cost is refused; codes are unique.
    $this->postJson('/api/v1/assets', ['location_id' => $shop, 'code' => 'X1', 'name' => 'X', 'kind' => 'other',
        'purchase_date' => today()->toDateString(), 'cost' => 100, 'residual_value' => 200, 'useful_life_months' => 12])
        ->assertUnprocessable()->assertJsonValidationErrors('residual_value');
    $code = $this->getJson("/api/v1/assets/{$id}")->json('data.code');
    $this->postJson('/api/v1/assets', ['location_id' => $shop, 'code' => $code, 'name' => 'Y', 'kind' => 'other',
        'purchase_date' => today()->toDateString(), 'cost' => 100, 'useful_life_months' => 12])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
});

it('records a maintenance cost once, as a maintenance expense at the asset\'s shop', function () {
    [$b, $admin, $shop] = svBusiness();
    stHeaders($admin);
    $id = eqAsset($shop);

    $entry = $this->postJson("/api/v1/assets/{$id}/maintenance", ['maintenance_date' => today()->toDateString(), 'kind' => 'service',
        'description' => 'Drum cleaned', 'cost' => 45000, 'next_due_on' => today()->addDays(5)->toDateString()])->assertCreated();
    $expense = BusinessContext::run($b, fn () => DB::table('expenses')->where('id', $entry->json('data.expense_id'))->first());
    expect($expense->category)->toBe('maintenance')->and((float) $expense->amount)->toBe(45000.0)
        ->and((int) $expense->location_id)->toBe($shop)->and($expense->expense_date)->toBe(today()->toDateString());

    // No cost: no expense.
    $free = $this->postJson("/api/v1/assets/{$id}/maintenance", ['maintenance_date' => today()->toDateString(), 'kind' => 'repair', 'description' => 'Checked'])
        ->assertCreated();
    expect($free->json('data.expense_id'))->toBeNull()
        ->and(BusinessContext::run($b, fn () => DB::table('expenses')->where('category', 'maintenance')->count()))->toBe(1);

    // The P&L counts it as an expense.
    $this->getJson('/api/v1/reports/pnl?from='.today()->toDateString().'&to='.today()->toDateString())->assertOk()
        ->assertJsonPath('data.expenses', '45000.00');

    $this->getJson("/api/v1/assets/{$id}")->assertOk()->assertJsonCount(2, 'data.maintenance')
        ->assertJsonPath('data.maintenance.0.description', 'Checked');
});

it('shows asset value and maintenance due on the dashboard; the latest entry sets the due date', function () {
    [, $admin, $shop] = svBusiness();
    stHeaders($admin);
    $copier = eqAsset($shop, ['code' => 'PC-01']);
    eqAsset($shop, ['code' => 'PC-02', 'purchase_date' => today()->subMonths(70)->toDateString()]);
    $this->postJson("/api/v1/assets/{$copier}/maintenance", ['maintenance_date' => today()->subDays(30)->toDateString(), 'kind' => 'service',
        'description' => 'Service', 'next_due_on' => today()->subDay()->toDateString()])->assertCreated();

    $equipment = $this->getJson("/api/v1/dashboard?location_id={$shop}")->assertOk()->json('data.stationery.equipment');
    expect($equipment['asset_value'])->toBe('1200000.00')  // 1,000,000 + 200,000
        ->and($equipment['maintenance_due'])->toHaveCount(1)
        ->and($equipment['maintenance_due'][0])->toMatchArray(['code' => 'PC-01', 'overdue' => true]);
    $this->getJson('/api/v1/assets')->assertOk()->assertJsonPath('data.0.code', 'PC-01')->assertJsonPath('data.0.maintenance_due', true);

    // Serviced today with no next date: nothing is due any more.
    $this->postJson("/api/v1/assets/{$copier}/maintenance", ['maintenance_date' => today()->toDateString(), 'kind' => 'service', 'description' => 'Done'])
        ->assertCreated();
    expect($this->getJson("/api/v1/dashboard?location_id={$shop}")->json('data.stationery.equipment.maintenance_due'))->toBe([]);
});

it('reports depreciation for a period', function () {
    [, $admin, $shop] = svBusiness();
    stHeaders($admin);
    eqAsset($shop, ['code' => 'A1']);
    $from = today()->subMonths(2)->toDateString();

    // Months 8 to 10 of 50: 2 × 20,000.
    $this->getJson("/api/v1/reports/depreciation?from={$from}&to=".today()->toDateString())->assertOk()
        ->assertJsonPath('data.rows.0.book_value_start', '1040000.00')
        ->assertJsonPath('data.rows.0.book_value_end', '1000000.00')
        ->assertJsonPath('data.total_depreciation', '40000.00');
});

it('keeps the equipment register to equipment.manage and to stationery', function () {
    [$b, , $shop] = svBusiness();
    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);
    $this->getJson('/api/v1/assets', stHeaders($seller))->assertForbidden()->assertJsonPath('permission', 'equipment.manage');
    $this->getJson('/api/v1/reports/depreciation', stHeaders($seller))->assertForbidden();

    $retailAdmin = User::factory()->admin()->create(['business_id' => 1]);
    $this->getJson('/api/v1/assets', stHeaders($retailAdmin))->assertForbidden();
});

it('needs equipment.manage for the dashboard figures, and expenses.record for a maintenance cost', function () {
    [$b, $admin, $shop] = svBusiness();
    stHeaders($admin);
    $id = eqAsset($shop);
    $role = fn (array $permissions) => BusinessContext::run($b, fn () => Role::create([
        'name' => 'Custom '.uniqid(), 'base_role' => 'admin', 'permissions' => $permissions, 'is_builtin' => false,
    ]));

    // An admin-based role without equipment.manage: no equipment block on the dashboard.
    $manager = User::factory()->admin()->create(['business_id' => $b->id, 'role_id' => $role(['dashboard.business', 'expenses.record'])->id]);
    $data = $this->getJson("/api/v1/dashboard?location_id={$shop}", stHeaders($manager))->assertOk()->json('data.stationery');
    expect($data)->not->toHaveKey('equipment')->toHaveKey('today');

    // equipment.manage without expenses.record: maintenance without a cost only.
    $tech = User::factory()->admin()->create(['business_id' => $b->id, 'role_id' => $role(['equipment.manage'])->id]);
    stHeaders($tech);
    $this->postJson("/api/v1/assets/{$id}/maintenance", ['maintenance_date' => today()->toDateString(), 'kind' => 'repair', 'description' => 'Fixed', 'cost' => 5000])
        ->assertForbidden()->assertJsonPath('permission', 'expenses.record');
    $this->postJson("/api/v1/assets/{$id}/maintenance", ['maintenance_date' => today()->toDateString(), 'kind' => 'repair', 'description' => 'Checked'])
        ->assertCreated();
    expect(BusinessContext::run($b, fn () => DB::table('expenses')->count()))->toBe(0);
});
