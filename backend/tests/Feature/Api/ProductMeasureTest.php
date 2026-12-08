<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function pmeasModules(array $modules): void
{
    DB::table('businesses')->where('id', 1)->update([
        'is_active' => true,
        'plan_id' => Plan::where('code', 'professional')->value('id'),
        'modules' => json_encode($modules),
        'trial_ends_at' => now()->addDays(30)->toDateString(),
    ]);
}

function pmeasOn(): void
{
    pmeasModules(Business::MODULES);
}

function pmeasOff(): void
{
    pmeasModules(array_values(array_diff(Business::MODULES, ['measured_products'])));
}

function pmeasAdmin(): User
{
    app('auth')->forgetGuards();
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);

    return $admin;
}

function pmeasCategory(): int
{
    return DB::table('categories')->insertGetId(['name' => 'PMeas'.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
}

function pmeasProduct(string $measure = 'piece'): int
{
    return DB::table('products')->insertGetId([
        'category_id' => pmeasCategory(), 'name' => 'PMeas '.uniqid(), 'measure' => $measure,
        'wholesale_price' => 1000, 'retail_price' => 1500, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function pmeasMove(int $productId, string $qty, int $userId): void
{
    $shop = DB::table('locations')->insertGetId([
        'name' => 'PMeas Shop '.uniqid(), 'type' => 'shop', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('stock_movements')->insert([
        'product_id' => $productId, 'location_id' => $shop, 'movement_type' => 'purchase', 'quantity' => $qty,
        'reference_type' => 'test', 'reference_id' => 1, 'unit_cost' => 500, 'performed_by' => $userId, 'created_at' => now(),
    ]);
}

function pmeasPayload(array $over = []): array
{
    return array_merge([
        'category_id' => pmeasCategory(), 'name' => 'PMeas '.uniqid(),
        'wholesale_price' => 8000, 'retail_price' => 12000,
    ], $over);
}

it('creates a kg product with a decimal wholesale threshold', function () {
    pmeasOn();
    pmeasAdmin();

    $this->postJson('/api/v1/products', pmeasPayload(['measure' => 'kg', 'wholesale_threshold' => 2.5]))
        ->assertCreated()
        ->assertJsonPath('data.measure', 'kg')
        ->assertJsonPath('data.wholesale_threshold', '2.500');
});

it('refuses a measure when the module is off', function () {
    pmeasOff();
    pmeasAdmin();

    $this->postJson('/api/v1/products', pmeasPayload(['measure' => 'kg']))
        ->assertStatus(422)->assertJsonValidationErrors('measure');
    $this->postJson('/api/v1/products', pmeasPayload(['measure' => 'piece']))
        ->assertCreated()->assertJsonPath('data.measure', 'piece');
    pmeasOn();
});

it('refuses a decimal threshold on a piece product', function () {
    pmeasOn();
    pmeasAdmin();

    $this->postJson('/api/v1/products', pmeasPayload(['measure' => 'piece', 'wholesale_threshold' => 2.5]))
        ->assertStatus(422)->assertJsonValidationErrors('wholesale_threshold');
});

it('switches piece to kg even with stock history', function () {
    pmeasOn();
    $admin = pmeasAdmin();
    $id = pmeasProduct('piece');
    pmeasMove($id, '10', $admin->id);

    $this->patchJson("/api/v1/products/{$id}", ['measure' => 'kg'])
        ->assertOk()->assertJsonPath('data.measure', 'kg');
});

it('switches kg back to piece while all quantities are whole', function () {
    pmeasOn();
    $admin = pmeasAdmin();
    $id = pmeasProduct('kg');
    pmeasMove($id, '10', $admin->id);

    $this->patchJson("/api/v1/products/{$id}", ['measure' => 'piece'])
        ->assertOk()->assertJsonPath('data.measure', 'piece');
});

it('refuses kg to piece after a fractional sale even when stock is whole', function () {
    pmeasOn();
    $admin = pmeasAdmin();
    $id = pmeasProduct('kg');
    pmeasMove($id, '10', $admin->id);
    pmeasMove($id, '-0.5', $admin->id);
    pmeasMove($id, '0.5', $admin->id);

    $this->patchJson("/api/v1/products/{$id}", ['measure' => 'piece'])
        ->assertStatus(422)->assertJsonPath('code', 'measure_locked');
});

it('keeps editing a kg product after the module is switched off', function () {
    pmeasOn();
    pmeasAdmin();
    $id = pmeasProduct('kg');
    pmeasOff();

    $this->patchJson("/api/v1/products/{$id}", ['name' => 'Renamed kg', 'measure' => 'kg'])
        ->assertOk()->assertJsonPath('data.name', 'Renamed kg');
    pmeasOn();
});

it('refuses switching to piece while the stored threshold has decimals', function () {
    pmeasOn();
    pmeasAdmin();
    $id = pmeasProduct('kg');
    DB::table('products')->where('id', $id)->update(['wholesale_threshold' => '2.500']);

    $this->patchJson("/api/v1/products/{$id}", ['measure' => 'piece'])
        ->assertStatus(422)->assertJsonValidationErrors('wholesale_threshold');
    expect(DB::table('products')->where('id', $id)->value('measure'))->toBe('kg');
});

it('switches to piece when a whole threshold is sent along with a decimal stored one', function () {
    pmeasOn();
    pmeasAdmin();
    $id = pmeasProduct('kg');
    DB::table('products')->where('id', $id)->update(['wholesale_threshold' => '2.500']);

    $this->patchJson("/api/v1/products/{$id}", ['measure' => 'piece', 'wholesale_threshold' => 3])
        ->assertOk()->assertJsonPath('data.measure', 'piece');
});

it('reports stock and fractional history on show', function () {
    pmeasOn();
    $admin = pmeasAdmin();
    $id = pmeasProduct('kg');

    $this->getJson("/api/v1/products/{$id}")
        ->assertOk()->assertJsonPath('data.has_stock_history', false)->assertJsonPath('data.has_fractional_history', false);

    pmeasMove($id, '0.5', $admin->id);

    $this->getJson("/api/v1/products/{$id}")
        ->assertOk()->assertJsonPath('data.has_stock_history', true)->assertJsonPath('data.has_fractional_history', true);
});
