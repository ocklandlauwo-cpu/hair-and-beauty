<?php

use App\Models\Business;
use App\Models\Location;
use App\Models\Plan;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\Auth;

/* Stationery business type, stage 1 (spec 2026-12-18-stationery-business-design.md). */

function stHeaders(User $user): array
{
    Auth::forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
}

function stSuper(): array
{
    return stHeaders(User::factory()->superAdmin()->create());
}

function stPayload(array $over = []): array
{
    $u = uniqid();

    return array_replace([
        'business_type' => 'stationery',
        'name' => "Stationery {$u}", 'industry' => 'stationery', 'contact_phone' => '0754 000 222', 'owner_name' => 'Owner',
        'plan_id' => Plan::where('code', 'stat_business')->value('id'), 'start' => 'trial',
        'admin' => ['name' => 'Admin', 'email' => "st-{$u}@example.com", 'password' => 'secret-pass-1'],
        'store_name' => 'Main Store', 'shops' => ['Mbagala Shop', 'Kariakoo Shop'],
    ], $over);
}

/** @return array{0: Business, 1: User} */
function stCreate(array $over = []): array
{
    $id = test()->postJson('/api/v1/platform/businesses', stPayload($over), stSuper())->assertCreated()->json('data.id');
    $b = Business::findOrFail($id);
    $admin = User::withoutGlobalScopes()->where('business_id', $b->id)->firstOrFail();

    return [$b, $admin];
}

function stLocations(Business $b): array
{
    return BusinessContext::run($b, fn () => Location::orderBy('type')->orderBy('name')->get(['name', 'type'])->map(fn ($l) => "{$l->type}:{$l->name}")->all());
}

it('seeds three stationery plans copied from the retail ones', function () {
    foreach (['starter', 'business', 'professional'] as $code) {
        $retail = Plan::where('code', $code)->firstOrFail();
        $stat = Plan::where('code', "stat_{$code}")->firstOrFail();
        expect($stat->business_type)->toBe('stationery')
            ->and((float) $stat->monthly_price)->toBe((float) $retail->monthly_price)
            ->and($stat->max_shops)->toBe($retail->max_shops)
            ->and($stat->max_users)->toBe($retail->max_users)
            ->and($stat->max_products)->toBe($retail->max_products)
            ->and($stat->features)->toBe($retail->features);
    }
});

it('creates a stationery business with a store, shops and distribution', function () {
    [$b] = stCreate();

    expect($b->business_type)->toBe('stationery')
        ->and($b->modules)->toBe(['distribution'])
        ->and($b->settings['single_shop'] ?? false)->toBeFalse()
        ->and(stLocations($b))->toBe(['shop:Kariakoo Shop', 'shop:Mbagala Shop', 'store:Main Store']);
});

it('creates a single-shop stationery business: one shop, no store, purchases straight into it', function () {
    [$b] = stCreate(['single_shop' => true, 'shops' => ['Mbagala Shop'], 'store_name' => null]);

    expect($b->modules)->toBe([])
        ->and($b->settings['single_shop'])->toBeTrue()
        ->and(stLocations($b))->toBe(['shop:Mbagala Shop']);

    // Exactly one shop.
    $this->postJson('/api/v1/platform/businesses', stPayload(['single_shop' => true, 'shops' => ['A', 'B']]), stSuper())
        ->assertUnprocessable()->assertJsonValidationErrors('shops');
});

it('refuses a second shop for a single-shop business', function () {
    [$b, $admin] = stCreate(['single_shop' => true, 'shops' => ['Only Shop'], 'store_name' => null]);

    $this->postJson("/api/v1/platform/businesses/{$b->id}/locations", ['name' => 'Second', 'type' => 'shop'], stSuper())
        ->assertUnprocessable()->assertJsonValidationErrors('type');
    $this->postJson('/api/v1/locations', ['name' => 'Second', 'type' => 'shop'], stHeaders($admin))
        ->assertUnprocessable()->assertJsonValidationErrors('type');
});

it('puts a stationery business only on a stationery plan', function () {
    $this->postJson('/api/v1/platform/businesses', stPayload(['plan_id' => Plan::where('code', 'business')->value('id')]), stSuper())
        ->assertUnprocessable()->assertJsonValidationErrors('plan_id');
});

it('opens the retail screens to stationery and keeps vehicle screens closed', function () {
    [$b, $admin] = stCreate();
    $h = stHeaders($admin);

    foreach (['/api/v1/products', '/api/v1/categories', '/api/v1/stock', '/api/v1/sales', '/api/v1/purchases', '/api/v1/dashboard'] as $url) {
        $this->getJson($url, $h)->assertOk();
    }
    $this->getJson('/api/v1/vehicles', $h)->assertForbidden()->assertJsonPath('code', 'business_type_mismatch');

    $me = $this->getJson('/api/v1/auth/me', $h)->assertOk();
    expect($me->json('data.business.business_type'))->toBe('stationery')
        ->and($me->json('data.permissions'))->toContain('sales.record', 'purchases.record')
        ->and($me->json('data.permissions'))->not->toContain('fleet.view')
        ->and(array_keys($me->json('data.business.entitlements.limits')))->toBe(['shops', 'users', 'products']);
});

it('keeps retail and vehicle businesses as they are', function () {
    $retail = Business::findOrFail(1);
    expect($retail->business_type)->toBe('retail');
    $this->getJson('/api/v1/platform/businesses?type=stationery', stSuper())->assertOk();
});
