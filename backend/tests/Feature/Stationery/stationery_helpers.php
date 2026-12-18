<?php

use App\Models\Business;
use App\Models\Location;
use App\Models\Plan;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/* Shared helpers of the stationery tests. */

/** Signs $user in the way the rest of the suite does (the database context then follows the user). */
function stHeaders(User $user): array
{
    Auth::forgetGuards();
    Permissions::forget();
    Sanctum::actingAs($user);

    return [];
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

/** A single-shop stationery business: [business, admin, shop id]. */
function svBusiness(): array
{
    [$b, $admin] = stCreate(['single_shop' => true, 'shops' => ['Shop'], 'store_name' => null,
        'start' => 'payment', 'payment' => ['billing_cycle' => 'monthly', 'amount' => 40000, 'payment_method' => 'cash', 'paid_at' => now()->toDateString()]]);
    $shop = BusinessContext::run($b, fn () => DB::table('locations')->where('type', 'shop')->value('id'));

    return [$b, $admin, $shop];
}

/** A product bought into the shop: $qty units at $cost each. */
function svStocked(User $admin, int $shop, string $name, int $qty, float $cost, float $price = 100): int
{
    $h = stHeaders($admin);
    $cat = test()->postJson('/api/v1/categories', ['name' => 'Cat '.uniqid()], $h)->assertCreated()->json('data.id');
    $id = test()->postJson('/api/v1/products', ['category_id' => $cat, 'name' => $name.' '.uniqid(), 'wholesale_price' => $price, 'retail_price' => $price], $h)
        ->assertCreated()->json('data.id');
    test()->postJson('/api/v1/purchases', ['purchase_date' => now()->toDateString(), 'location_id' => $shop,
        'items' => [['product_id' => $id, 'quantity' => $qty, 'unit_cost' => $cost]]], $h)->assertCreated();

    return $id;
}

function svStock(Business $b, int $productId): float
{
    return (float) BusinessContext::run($b, fn () => DB::table('stock_movements')->where('product_id', $productId)->sum('quantity'));
}

function svSale(int $shop, array $body): TestResponse
{
    return test()->postJson('/api/v1/sales', array_merge(['location_id' => $shop, 'payment_method' => 'cash', 'sale_date' => now()->toDateString()], $body));
}
