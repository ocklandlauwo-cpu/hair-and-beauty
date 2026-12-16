<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

test('command creates a super admin with no business', function () {
    $this->artisan('platform:create-super-admin', ['email' => 'root@platform.test', 'name' => 'Root'])
        ->expectsQuestion('Password', 'secret-pass-1')
        ->expectsQuestion('Confirm password', 'secret-pass-1')
        ->assertSuccessful();

    $u = User::withoutGlobalScopes()->where('email', 'root@platform.test')->firstOrFail();
    expect($u->role)->toBe('super_admin')->and($u->business_id)->toBeNull();
});

test('command fails on password mismatch, short password or taken email', function () {
    $this->artisan('platform:create-super-admin', ['email' => 'a@platform.test', 'name' => 'A'])
        ->expectsQuestion('Password', 'secret-pass-1')
        ->expectsQuestion('Confirm password', 'different-pass')
        ->assertFailed();

    $this->artisan('platform:create-super-admin', ['email' => 'a@platform.test', 'name' => 'A'])
        ->expectsQuestion('Password', 'short')
        ->expectsQuestion('Confirm password', 'short')
        ->assertFailed();

    $existing = User::factory()->admin()->create();
    $this->artisan('platform:create-super-admin', ['email' => $existing->email, 'name' => 'Dup'])
        ->assertFailed();

    expect(User::withoutGlobalScopes()->where('email', 'a@platform.test')->exists())->toBeFalse();
});

test('super admin lists businesses with user counts', function () {
    Sanctum::actingAs(User::factory()->superAdmin()->create());

    $rows = collect($this->getJson('/api/v1/platform/businesses')->assertOk()->json('data'));
    $hb = $rows->firstWhere('slug', 'hair-beauty');

    expect($hb)->not->toBeNull()
        ->and($hb['users_count'])->toBeGreaterThanOrEqual(1)
        ->and(array_keys($hb))->toEqualCanonicalizing(['id', 'name', 'slug', 'business_type', 'industry', 'owner_name', 'phone', 'plan', 'is_active', 'users_count', 'access', 'logo_url', 'wholesale']);
    expect($rows->pluck('name')->all())->toBe($rows->pluck('name')->sort()->values()->all());
});

test('business admin cannot list businesses', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $this->getJson('/api/v1/platform/businesses')->assertForbidden();
});

test('super admin gets no 5xx and no business data from business endpoints', function () {
    $cat = Category::create(['name' => 'SA Cat '.uniqid()]);
    $p = Product::create(['category_id' => $cat->id, 'name' => 'Secret Product', 'sku' => 'SA-'.uniqid(), 'unit' => 'pcs',
        'retail_price' => 100, 'wholesale_price' => 90, 'wholesale_threshold' => 5, 'latest_cost' => 50]);
    Sanctum::actingAs(User::factory()->superAdmin()->create());

    foreach (['/api/v1/products', '/api/v1/sales', '/api/v1/locations', '/api/v1/dashboard'] as $url) {
        $res = $this->getJson($url);
        expect($res->status())->toBeLessThan(500, "$url returned {$res->status()}");
        expect($res->getContent())->not->toContain('Secret Product')->not->toContain('"sku":"'.$p->sku.'"');
    }
});
