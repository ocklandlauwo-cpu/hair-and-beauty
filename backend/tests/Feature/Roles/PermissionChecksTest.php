<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\Role;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * Project 4, Task 3: role checks now read permissions.
 *
 * - A custom role on a base role gains exactly the keys it is given, and loses the defaults it
 *   is not given.
 * - Policy checks the access matrix cannot see (RLS hides the record, or the route 500s first)
 *   are pinned here at the policy level for each built-in base role.
 */

function pcPinBusiness(): void
{
    DB::table('businesses')->where('id', 1)->update([
        'is_active' => true,
        'plan_id' => Plan::where('code', 'professional')->value('id'),
        'modules' => json_encode(Business::MODULES),
        'trial_ends_at' => now()->addDays(30)->toDateString(),
        'settings' => DB::raw("COALESCE(settings, '{}'::jsonb) - 'direct_purchase_roles'"),
    ]);
}

function pcShop(): int
{
    return BusinessContext::run(1, fn () => DB::table('locations')->insertGetId([
        'name' => 'Perm Shop '.uniqid(), 'type' => 'shop', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));
}

/** A non-builtin role in business 1 on $base with $permissions. */
function pcCustomRole(string $base, array $permissions): Role
{
    return BusinessContext::run(1, fn () => Role::create([
        'name' => 'Custom '.uniqid(), 'base_role' => $base, 'permissions' => $permissions, 'is_builtin' => false,
    ]));
}

function pcSeller(int $shop, ?Role $role = null): User
{
    $attrs = ['business_id' => 1, 'location_id' => $shop];
    if ($role !== null) {
        $attrs['role_id'] = $role->id;
    }

    return User::factory()->seller()->create($attrs);
}

function pcSale(int $shop, int $sellerId): int
{
    return BusinessContext::run(1, fn () => DB::table('sales')->insertGetId([
        'location_id' => $shop, 'sold_by' => $sellerId, 'payment_method' => 'cash', 'total_amount' => 150,
        'discount_amount' => 0, 'is_reverted' => false, 'sale_date' => now()->toDateString(),
        'created_at' => now(), 'updated_at' => now(),
    ]));
}

beforeEach(function () {
    pcPinBusiness();
    Permissions::forget();
});

// ── Custom Seller-based roles ───────────────────────────────────────────────

it('lets a custom Seller-based role with sales.revert revert a sale in its own shop', function () {
    $shop = pcShop();
    $role = pcCustomRole('seller', [...Permissions::DEFAULTS['seller'], 'sales.revert']);
    $seller = pcSeller($shop, $role);
    expect((int) $seller->fresh()->role_id)->toBe($role->id);
    $sale = pcSale($shop, $seller->id);

    Sanctum::actingAs($seller);
    $this->postJson("/api/v1/sales/{$sale}/revert", ['reason' => 'Wrong item rung up'])
        ->assertOk()
        ->assertJsonPath('data.is_reverted', true)
        ->assertJsonPath('data.reverted_by', $seller->id);
});

it('refuses the plain built-in Seller a sale revert', function () {
    $shop = pcShop();
    $seller = pcSeller($shop);
    $sale = pcSale($shop, $seller->id);

    Sanctum::actingAs($seller);
    $this->postJson("/api/v1/sales/{$sale}/revert", ['reason' => 'Wrong item rung up'])->assertForbidden();
    expect(BusinessContext::run(1, fn () => DB::table('sales')->where('id', $sale)->value('is_reverted')))->toBeFalse();
});

it('refuses a custom Seller-based role a sale revert in another shop', function () {
    $shop = pcShop();
    $other = pcShop();
    $role = pcCustomRole('seller', [...Permissions::DEFAULTS['seller'], 'sales.revert']);
    $seller = pcSeller($shop, $role);
    $sale = pcSale($other, pcSeller($other)->id);

    Sanctum::actingAs($seller);
    // RLS hides the other shop's sale (404) or the own-shop rule refuses it (403): never reverted.
    $status = $this->postJson("/api/v1/sales/{$sale}/revert", ['reason' => 'Wrong item rung up'])->status();
    expect($status)->toBeIn([403, 404]);
    expect(BusinessContext::run(1, fn () => DB::table('sales')->where('id', $sale)->value('is_reverted')))->toBeFalse();
});

it('refuses a custom Seller-based role without sales.record a sale', function () {
    $shop = pcShop();
    $keys = array_values(array_diff(Permissions::DEFAULTS['seller'], ['sales.record']));
    $seller = pcSeller($shop, pcCustomRole('seller', $keys));

    Sanctum::actingAs($seller);
    $this->postJson('/api/v1/sales', [])->assertForbidden();

    // The built-in Seller gets past authorization to validation.
    app('auth')->forgetGuards();
    Sanctum::actingAs(pcSeller($shop));
    $this->postJson('/api/v1/sales', [])->assertUnprocessable();
});
