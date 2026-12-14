<?php

use App\Models\Business;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Role;
use App\Models\User;
use App\Services\Platform\CreateBusiness;
use App\Support\BusinessContext;
use App\Support\BusinessDefaults;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * Project 4, Task 4: roles management, role assignment on users, new-business defaults.
 *
 * Business 1 (dev data, pinned to Professional) is used where many admins are fine; the last-admin
 * tests use a business made by the wizard, which has exactly one admin.
 */

function rmPin(): void
{
    DB::table('businesses')->where('id', 1)->update([
        'is_active' => true,
        'plan_id' => Plan::where('code', 'professional')->value('id'),
        'modules' => json_encode(Business::MODULES),
        'trial_ends_at' => now()->addDays(30)->toDateString(),
    ]);
}

function rmAs(User $user): void
{
    app('auth')->forgetGuards();
    Permissions::forget();
    Sanctum::actingAs($user);
}

function rmAdmin(int $businessId = 1): User
{
    return User::factory()->admin()->create(['business_id' => $businessId]);
}

function rmRole(string $base, array $permissions, int $businessId = 1, ?string $name = null): Role
{
    return BusinessContext::run($businessId, fn () => Role::create([
        'name' => $name ?? 'RM '.uniqid(), 'base_role' => $base, 'permissions' => $permissions, 'is_builtin' => false,
    ]));
}

function rmBuiltin(string $base, int $businessId = 1): Role
{
    return BusinessContext::run($businessId, fn () => Role::where('base_role', $base)->where('is_builtin', true)->firstOrFail());
}

function rmShop(int $businessId = 1): int
{
    return BusinessContext::run($businessId, fn () => DB::table('locations')->insertGetId([
        'name' => 'RM Shop '.uniqid(), 'type' => 'shop', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));
}

/** A new business through the wizard service: one admin, the built-ins and the payment methods. */
function rmNewBusiness(): array
{
    $u = uniqid();
    $business = app(CreateBusiness::class)->handle([
        'name' => "RM Biz {$u}", 'industry' => 'retail', 'contact_phone' => '0754 000 111', 'owner_name' => 'Owner',
        'plan_id' => Plan::where('code', 'professional')->value('id'), 'start' => 'trial',
        'admin' => ['name' => 'First Admin', 'email' => "rm-admin-{$u}@example.com", 'password' => 'secret-pass-1'],
        'business_type' => 'retail', 'store_name' => 'Main Store', 'shops' => ['Shop A'],
    ], null);
    $admin = User::withoutGlobalScopes()->where('business_id', $business->id)->sole();

    return [$business, $admin];
}

function rmUserPayload(array $extra = []): array
{
    $u = uniqid();

    return $extra + ['name' => 'RM User', 'email' => "rm-{$u}@example.com", 'password' => 'secret-pass-1'];
}

beforeEach(function () {
    rmPin();
    Permissions::forget();
});

// ── Reading ─────────────────────────────────────────────────────────────────

it('lists the business roles, built-ins first, with the permissions they show', function () {
    $role = rmRole('seller', ['sales.revert', 'sales.record']);
    rmAs(rmAdmin());

    $data = $this->getJson('/api/v1/roles')->assertOk()->json('data');

    expect(array_slice(array_column($data, 'name'), 0, 3))->toBe(['Administrator', 'Store Keeper', 'Seller'])
        ->and(array_keys($data[0]))->toBe(['id', 'name', 'base_role', 'is_builtin', 'locked', 'permissions', 'users_count'])
        ->and($data[0]['locked'])->toBeTrue()
        ->and($data[0]['permissions'])->toBe(Permissions::keysForType('retail'))
        ->and($data[1]['locked'])->toBeFalse()
        ->and($data[1]['permissions'])->toBe(Permissions::DEFAULTS['store_keeper'])
        ->and($data[2]['permissions'])->toBe(Permissions::DEFAULTS['seller']);

    $mine = collect($data)->firstWhere('id', $role->id);
    // Stored without stock.view: the base's fixed key is shown anyway, in catalogue order.
    expect($mine['permissions'])->toBe(['sales.record', 'sales.revert', 'stock.view'])
        ->and($mine['is_builtin'])->toBeFalse()
        ->and($mine['users_count'])->toBe(0);
});

it('serves the permission catalogue with the fixed_by_base flags', function () {
    rmAs(rmAdmin());
    $data = $this->getJson('/api/v1/permissions')->assertOk()->json('data');

    // Business 1 is retail: only its keys and their groups (Vehicle V1 Task 4).
    expect($data['groups'])->toBe(Permissions::groupsForType('retail'))
        ->and($data['groups'])->toBe(array_values(array_diff(Permissions::GROUPS, ['Fleet', 'Rent'])))
        ->and(count($data['permissions']))->toBe(count(Permissions::keysForType('retail')))
        ->and($data['permissions'][0])->toBe([
            'key' => 'sales.record', 'label' => 'Record sales', 'group' => 'Sales', 'allowed_bases' => ['admin', 'seller'], 'fixed_by_base' => false,
        ]);
    $fixed = collect($data['permissions'])->where('fixed_by_base', true)->pluck('key')->all();
    expect($fixed)->toBe(['sales.view_all', 'stock.view', 'expenses.view_all', 'dashboard.business']);

    $seller = collect($data['base_roles'])->firstWhere('key', 'seller');
    expect($seller['label'])->toBe('Seller')
        ->and($seller['fixed'])->toBe(['stock.view'])
        ->and($seller['grantable'])->not->toContain('stock.view')->toContain('sales.revert')->not->toContain('users.manage');
});

it('lets a users.manage holder without roles.manage read roles, but not write them', function () {
    $manager = User::factory()->admin()->create(['business_id' => 1, 'role_id' => rmRole('admin', ['users.manage', ...Permissions::DEFAULTS['seller']])->id]);
    rmAs($manager);

    $this->getJson('/api/v1/roles')->assertOk();
    $this->getJson('/api/v1/permissions')->assertOk();
    $this->postJson('/api/v1/roles', ['name' => 'X '.uniqid(), 'base_role' => 'seller', 'permissions' => []])
        ->assertForbidden()->assertJson(['code' => 'permission_denied', 'permission' => 'roles.manage']);
});

it('refuses the built-in Store Keeper and Seller every roles endpoint', function () {
    $shop = rmShop();
    $role = rmRole('seller', []);
    foreach ([User::factory()->storeKeeper()->create(['business_id' => 1]), User::factory()->seller()->create(['business_id' => 1, 'location_id' => $shop])] as $user) {
        rmAs($user);
        $this->getJson('/api/v1/roles')->assertForbidden();
        $this->getJson('/api/v1/permissions')->assertForbidden();
        $this->postJson('/api/v1/roles', ['name' => 'X', 'base_role' => 'seller', 'permissions' => []])->assertForbidden();
        $this->putJson("/api/v1/roles/{$role->id}", ['name' => 'Y'])->assertForbidden();
        $this->deleteJson("/api/v1/roles/{$role->id}")->assertForbidden();
    }
    expect(Role::withoutGlobalScopes()->whereKey($role->id)->exists())->toBeTrue();
});

// ── Create ──────────────────────────────────────────────────────────────────

it('creates a custom role storing sorted unique keys plus its fixed keys, ignoring sent fixed keys', function () {
    rmAs(rmAdmin());
    $name = 'Senior Seller '.uniqid();

    $res = $this->postJson('/api/v1/roles', [
        'name' => "  {$name} ", 'base_role' => 'seller',
        'permissions' => ['sales.revert', 'sales.record', 'sales.record', 'stock.view'],
    ])->assertCreated();

    expect($res->json('data.name'))->toBe($name)
        ->and($res->json('data.base_role'))->toBe('seller')
        ->and($res->json('data.is_builtin'))->toBeFalse()
        ->and($res->json('data.permissions'))->toBe(['sales.record', 'sales.revert', 'stock.view']);
    $role = Role::findOrFail($res->json('data.id'));
    expect($role->permissions)->toBe(['sales.record', 'sales.revert', 'stock.view']);

    // Without stock.view sent, the base still gives it.
    $res = $this->postJson('/api/v1/roles', ['name' => 'Cashier '.uniqid(), 'base_role' => 'seller', 'permissions' => []])->assertCreated();
    expect($res->json('data.permissions'))->toBe(['stock.view']);
});

it('validates role names, base roles and permissions', function () {
    $existing = rmRole('seller', [], name: 'Night Shift '.uniqid());
    rmAs(rmAdmin());

    $this->postJson('/api/v1/roles', [])->assertUnprocessable()->assertJsonValidationErrors(['name', 'base_role', 'permissions']);
    // Unique per business, ignoring case.
    $this->postJson('/api/v1/roles', ['name' => mb_strtoupper($existing->name), 'base_role' => 'seller', 'permissions' => []])
        ->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $this->postJson('/api/v1/roles', ['name' => 'administrator', 'base_role' => 'admin', 'permissions' => []])
        ->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $this->postJson('/api/v1/roles', ['name' => 'X '.uniqid(), 'base_role' => 'super_admin', 'permissions' => []])
        ->assertUnprocessable()->assertJsonValidationErrors(['base_role']);
    $this->postJson('/api/v1/roles', ['name' => str_repeat('x', 61), 'base_role' => 'seller', 'permissions' => []])
        ->assertUnprocessable()->assertJsonValidationErrors(['name']);
    // A key outside the base (users.manage, and the fixed sales.view_all, on seller) or unknown.
    foreach ([['users.manage'], ['sales.view_all'], ['nope.nothing'], [5]] as $keys) {
        $this->postJson('/api/v1/roles', ['name' => 'X '.uniqid(), 'base_role' => 'seller', 'permissions' => $keys])
            ->assertUnprocessable()->assertJsonValidationErrors(['permissions']);
    }
    $this->postJson('/api/v1/roles', ['name' => 'X '.uniqid(), 'base_role' => 'store_keeper', 'permissions' => ['sales.record']])
        ->assertUnprocessable()->assertJsonValidationErrors(['permissions']);
});

it('refuses creating or editing a role holding keys the actor lacks', function () {
    // roles.manage without bank.manage.
    $actorRole = rmRole('admin', ['roles.manage', 'users.manage', 'news.manage']);
    $actor = User::factory()->admin()->create(['business_id' => 1, 'role_id' => $actorRole->id]);
    rmAs($actor);

    $this->postJson('/api/v1/roles', ['name' => 'Bankers '.uniqid(), 'base_role' => 'admin', 'permissions' => ['bank.manage']])
        ->assertForbidden()->assertJson(['code' => 'permission_denied', 'permission' => 'bank.manage']);
    $this->postJson('/api/v1/roles', ['name' => 'Newsroom '.uniqid(), 'base_role' => 'admin', 'permissions' => ['news.manage']])
        ->assertCreated();

    // Editing a role that holds a key the actor lacks, or granting one.
    $banker = rmRole('admin', ['bank.manage']);
    $this->putJson("/api/v1/roles/{$banker->id}", ['name' => 'Renamed '.uniqid()])
        ->assertForbidden()->assertJson(['permission' => 'bank.manage']);
    $this->deleteJson("/api/v1/roles/{$banker->id}")->assertForbidden();
    $plain = rmRole('admin', ['news.manage']);
    $this->putJson("/api/v1/roles/{$plain->id}", ['permissions' => ['news.manage', 'bank.manage']])
        ->assertForbidden()->assertJson(['permission' => 'bank.manage']);
    expect($plain->fresh()->permissions)->toBe(['news.manage']);
});

// ── Update and delete ───────────────────────────────────────────────────────

it('updates a custom role name and permissions, but never its base role', function () {
    $role = rmRole('seller', ['sales.record']);
    rmAs(rmAdmin());

    $res = $this->putJson("/api/v1/roles/{$role->id}", ['name' => 'Renamed '.uniqid(), 'permissions' => ['sales.revert', 'clients.create']])->assertOk();
    expect($res->json('data.permissions'))->toBe(['sales.revert', 'stock.view', 'clients.create'])
        ->and($role->fresh()->permissions)->toBe(['clients.create', 'sales.revert', 'stock.view']);

    // Resending the same base role is fine; another is not.
    $this->putJson("/api/v1/roles/{$role->id}", ['base_role' => 'seller'])->assertOk();
    $this->putJson("/api/v1/roles/{$role->id}", ['base_role' => 'store_keeper'])->assertUnprocessable()->assertJsonValidationErrors(['base_role']);
    // Its own name, any case, is not "taken".
    $this->putJson("/api/v1/roles/{$role->id}", ['name' => mb_strtoupper($role->fresh()->name)])->assertOk();
    expect($role->fresh()->base_role)->toBe('seller');
});

it('locks the built-in Administrator, and the name and base of the other built-ins', function () {
    rmAs(rmAdmin());
    $administrator = rmBuiltin('admin');
    $seller = rmBuiltin('seller');
    $before = $seller->permissions;

    $this->putJson("/api/v1/roles/{$administrator->id}", ['permissions' => []])->assertForbidden()->assertJson(['code' => 'builtin_role_locked']);
    $this->putJson("/api/v1/roles/{$administrator->id}", ['name' => 'Boss'])->assertForbidden()->assertJson(['code' => 'builtin_role_locked']);
    $this->deleteJson("/api/v1/roles/{$administrator->id}")->assertForbidden()->assertJson(['code' => 'builtin_role_locked']);
    expect($administrator->fresh()->name)->toBe('Administrator')->and($administrator->fresh()->permissions)->toBe([]);

    $this->putJson("/api/v1/roles/{$seller->id}", ['name' => 'Sales Staff'])->assertUnprocessable()->assertJson(['code' => 'builtin_role_locked']);
    $this->putJson("/api/v1/roles/{$seller->id}", ['base_role' => 'store_keeper'])->assertUnprocessable()->assertJson(['code' => 'builtin_role_locked']);
    $this->deleteJson("/api/v1/roles/{$seller->id}")->assertUnprocessable()->assertJson(['code' => 'builtin_role_locked']);
    expect($seller->fresh()->name)->toBe('Seller')->and($seller->fresh()->permissions)->toBe($before);

    // Its permissions may change (and the same name may be resent).
    $this->putJson("/api/v1/roles/{$seller->id}", ['name' => 'Seller', 'permissions' => ['sales.record']])->assertOk()
        ->assertJsonPath('data.permissions', ['sales.record', 'stock.view']);
    expect($seller->fresh()->permissions)->toBe(['sales.record', 'stock.view']);
});

it('clears memoised permissions after a role write', function () {
    $shop = rmShop();
    $role = rmRole('seller', ['sales.record']);
    $seller = User::factory()->seller()->create(['business_id' => 1, 'location_id' => $shop, 'role_id' => $role->id]);
    $admin = rmAdmin();
    rmAs($admin);
    expect(Permissions::for($seller))->not->toContain('sales.revert');

    // Same request lifecycle as memoisation: the write clears it.
    request()->attributes->set(Permissions::ATTRIBUTE, [$seller->id => ['role' => $role, 'keys' => ['sales.record']]]);
    $this->putJson("/api/v1/roles/{$role->id}", ['permissions' => ['sales.record', 'sales.revert']])->assertOk();
    expect(Permissions::for($seller->fresh()))->toContain('sales.revert');
});

it('deletes an unused custom role, and refuses one with users (role_in_use)', function () {
    $shop = rmShop();
    $unused = rmRole('seller', []);
    $used = rmRole('seller', []);
    User::factory()->seller()->create(['business_id' => 1, 'location_id' => $shop, 'role_id' => $used->id, 'is_active' => false]);
    rmAs(rmAdmin());

    $this->deleteJson("/api/v1/roles/{$used->id}")->assertUnprocessable()->assertJson(['code' => 'role_in_use', 'users_count' => 1]);
    expect(Role::whereKey($used->id)->exists())->toBeTrue();

    $this->deleteJson("/api/v1/roles/{$unused->id}")->assertNoContent();
    expect(Role::withoutGlobalScopes()->whereKey($unused->id)->exists())->toBeFalse();
});

// ── Another business ────────────────────────────────────────────────────────

it("keeps another business's roles invisible", function () {
    [$other] = rmNewBusiness();
    $foreign = rmRole('seller', ['sales.record'], $other->id);
    rmAs(rmAdmin());

    $ids = collect($this->getJson('/api/v1/roles')->assertOk()->json('data'))->pluck('id');
    expect($ids)->not->toContain($foreign->id)
        ->and($ids)->not->toContain(rmBuiltin('admin', $other->id)->id);

    $this->putJson("/api/v1/roles/{$foreign->id}", ['name' => 'Hijack'])->assertNotFound();
    $this->deleteJson("/api/v1/roles/{$foreign->id}")->assertNotFound();

    // Assigning its id is a validation error, on create and on update.
    $this->postJson('/api/v1/users', rmUserPayload(['role_id' => $foreign->id, 'location_id' => rmShop()]))
        ->assertUnprocessable()->assertJsonValidationErrors(['role_id']);
    $target = User::factory()->seller()->create(['business_id' => 1, 'location_id' => rmShop()]);
    $this->patchJson("/api/v1/users/{$target->id}", ['role_id' => $foreign->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['role_id']);
    expect(BusinessContext::run($other, fn () => $foreign->fresh()->name))->not->toBe('Hijack');
});

// ── Users: role assignment ──────────────────────────────────────────────────

it('creates a user on a custom role, the base role following it', function () {
    $role = rmRole('seller', ['sales.record', 'sales.revert']);
    $shop = rmShop();
    rmAs(rmAdmin());

    $res = $this->postJson('/api/v1/users', rmUserPayload(['role_id' => $role->id, 'location_id' => $shop]))->assertCreated();
    expect($res->json('data.role'))->toBe('seller')->and($res->json('data.role_id'))->toBe($role->id);

    // `role` alone (the old form) gives the built-in role of that base.
    $res = $this->postJson('/api/v1/users', rmUserPayload(['role' => 'store_keeper']))->assertCreated();
    expect($res->json('data.role_id'))->toBe(rmBuiltin('store_keeper')->id);

    // A `role` that contradicts role_id, a missing role, a bad id.
    $this->postJson('/api/v1/users', rmUserPayload(['role_id' => $role->id, 'role' => 'admin']))->assertUnprocessable()->assertJsonValidationErrors(['role']);
    $this->postJson('/api/v1/users', rmUserPayload())->assertUnprocessable()->assertJsonValidationErrors(['role']);
    $this->postJson('/api/v1/users', rmUserPayload(['role_id' => 'abc']))->assertUnprocessable()->assertJsonValidationErrors(['role_id']);
    $this->postJson('/api/v1/users', rmUserPayload(['role_id' => 999999999]))->assertUnprocessable()->assertJsonValidationErrors(['role_id']);
});

it('moves a user to a custom role on another base, and back to a built-in with role alone', function () {
    $keeperRole = rmRole('store_keeper', ['purchases.view']);
    $target = User::factory()->seller()->create(['business_id' => 1, 'location_id' => rmShop()]);
    rmAs(rmAdmin());

    $this->patchJson("/api/v1/users/{$target->id}", ['role_id' => $keeperRole->id, 'location_id' => null])->assertOk()
        ->assertJsonPath('data.role', 'store_keeper')->assertJsonPath('data.role_id', $keeperRole->id);

    // Resending the same base role keeps the custom role.
    $this->patchJson("/api/v1/users/{$target->id}", ['role' => 'store_keeper'])->assertOk()->assertJsonPath('data.role_id', $keeperRole->id);
    // Another base role alone: that base's built-in.
    $this->patchJson("/api/v1/users/{$target->id}", ['role' => 'seller'])->assertOk()->assertJsonPath('data.role_id', rmBuiltin('seller')->id);
});

it('refuses assigning a role holding keys the actor lacks', function () {
    $actor = User::factory()->admin()->create(['business_id' => 1, 'role_id' => rmRole('admin', ['users.manage', ...Permissions::DEFAULTS['seller']])->id]);
    $revertRole = rmRole('seller', ['sales.record', 'sales.revert']);
    $narrowRole = rmRole('seller', ['sales.record']);
    $target = User::factory()->seller()->create(['business_id' => 1, 'location_id' => rmShop()]);
    rmAs($actor);

    $this->postJson('/api/v1/users', rmUserPayload(['role_id' => $revertRole->id, 'location_id' => rmShop()]))
        ->assertForbidden()->assertJson(['code' => 'permission_denied', 'permission' => 'sales.revert']);
    $this->patchJson("/api/v1/users/{$target->id}", ['role_id' => $revertRole->id])
        ->assertForbidden()->assertJson(['permission' => 'sales.revert']);

    $this->patchJson("/api/v1/users/{$target->id}", ['role_id' => $narrowRole->id])->assertOk();
    // Resending the user's current role_id is not a role change.
    $this->patchJson("/api/v1/users/{$target->id}", ['role_id' => $narrowRole->id, 'name' => 'Renamed'])->assertOk();
});

it('still applies the user limit when creating on a custom role', function () {
    [$business, $admin] = rmNewBusiness();
    $role = rmRole('seller', ['sales.record'], $business->id);
    $shop = rmShop($business->id);
    // An inactive one-user test plan (never anyone's fallback): the first admin fills it.
    $plan = Plan::create([
        'code' => 'rm-'.uniqid(), 'name' => 'RM Limits', 'monthly_price' => 999999, 'annual_price' => 0,
        'max_shops' => 5, 'max_users' => 1, 'max_products' => null, 'sms_per_month' => 0, 'features' => [], 'is_active' => false,
    ]);
    DB::table('businesses')->where('id', $business->id)->update(['plan_id' => $plan->id]);
    rmAs($admin);

    $this->postJson('/api/v1/users', rmUserPayload(['role_id' => $role->id, 'location_id' => $shop]))
        ->assertStatus(422)->assertJson(['code' => 'plan_limit_reached']);
    $this->postJson('/api/v1/users', rmUserPayload(['role_id' => $role->id, 'location_id' => $shop, 'is_active' => false]))->assertCreated();
});

// ── Review Focus 3: the last Administrator ──────────────────────────────────

it('refuses moving or deactivating the last active Administrator (last_admin)', function () {
    [$business, $admin] = rmNewBusiness();
    $custom = rmRole('admin', ['users.manage'], $business->id);
    rmAs($admin);

    $this->patchJson("/api/v1/users/{$admin->id}", ['role_id' => $custom->id])->assertUnprocessable()->assertJson(['code' => 'last_admin']);
    $this->patchJson("/api/v1/users/{$admin->id}", ['role' => 'seller'])->assertUnprocessable()->assertJson(['code' => 'last_admin']);
    $this->patchJson("/api/v1/users/{$admin->id}", ['is_active' => false])->assertUnprocessable()->assertJson(['code' => 'last_admin']);
    $fresh = $admin->fresh();
    expect($fresh->role_id)->toBe(rmBuiltin('admin', $business->id)->id)->and($fresh->is_active)->toBeTrue()->and($fresh->role)->toBe('admin');

    // Other changes to the last Administrator are fine, as is resending its role.
    $this->patchJson("/api/v1/users/{$admin->id}", ['name' => 'Still Boss', 'role' => 'admin', 'role_id' => $fresh->role_id, 'is_active' => true])->assertOk();

    // A custom admin-based role user does not count as an Administrator.
    $deputy = BusinessContext::run($business, fn () => User::factory()->admin()->create(['business_id' => $business->id, 'role_id' => $custom->id]));
    $this->patchJson("/api/v1/users/{$admin->id}", ['is_active' => false])->assertUnprocessable()->assertJson(['code' => 'last_admin']);

    // With a second active Administrator, the first may move or be deactivated.
    $this->patchJson("/api/v1/users/{$deputy->id}", ['role_id' => $fresh->role_id])->assertOk();
    $this->patchJson("/api/v1/users/{$admin->id}", ['role_id' => $custom->id])->assertOk()->assertJsonPath('data.role_id', $custom->id);
    // Now the deputy is the last one.
    // The first admin, now on the narrow custom role, can't touch the Administrator any more.
    rmAs($admin->fresh());
    $this->patchJson("/api/v1/users/{$deputy->id}", ['is_active' => false])->assertForbidden();
    rmAs($deputy->fresh());
    $this->patchJson("/api/v1/users/{$deputy->id}", ['is_active' => false])->assertUnprocessable()->assertJson(['code' => 'last_admin']);
});

// ── Review Focus 2: the base role still scopes data ─────────────────────────

it('gives a Seller-based custom role with many permissions only its own shop in list endpoints', function () {
    $own = rmShop();
    $other = rmShop();
    $role = rmRole('seller', Permissions::grantableFor('seller'));
    $seller = User::factory()->seller()->create(['business_id' => 1, 'location_id' => $own, 'role_id' => $role->id]);
    $peer = User::factory()->seller()->create(['business_id' => 1, 'location_id' => $other]);
    expect(Permissions::for($seller))->toContain('sales.revert')->toContain('sales.record');

    BusinessContext::run(1, function () use ($own, $other, $seller, $peer) {
        foreach ([[$own, $seller->id], [$other, $peer->id]] as [$shop, $by]) {
            DB::table('sales')->insert([
                'location_id' => $shop, 'sold_by' => $by, 'payment_method' => 'cash', 'total_amount' => 150,
                'discount_amount' => 0, 'is_reverted' => false, 'sale_date' => now()->toDateString(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('expenses')->insert([
                'location_id' => $shop, 'category' => 'rent', 'amount' => 10, 'expense_date' => now()->toDateString(),
                'recorded_by' => $by, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });
    rmAs($seller);

    $sales = $this->getJson('/api/v1/sales')->assertOk()->json('data');
    expect($sales)->not->toBeEmpty()
        ->and(collect($sales)->pluck('location_id')->unique()->values()->all())->toBe([$own]);
    expect($this->getJson("/api/v1/sales?location_id={$other}")->assertOk()->json('data'))->toBe([]);

    $expenses = $this->getJson('/api/v1/expenses')->assertOk()->json('data');
    expect(collect($expenses)->pluck('location_id')->unique()->values()->all())->toBe([$own]);
});

// ── The new-business wizard ─────────────────────────────────────────────────

it('creates the built-in roles and payment methods with a new business, its admin on Administrator', function () {
    [$business, $admin] = rmNewBusiness();

    $roles = BusinessContext::run($business, fn () => Role::orderBy('id')->get(['name', 'base_role', 'permissions', 'is_builtin'])->toArray());
    expect($roles)->toBe([
        ['name' => 'Administrator', 'base_role' => 'admin', 'permissions' => [], 'is_builtin' => true],
        ['name' => 'Store Keeper', 'base_role' => 'store_keeper', 'permissions' => Permissions::DEFAULTS['store_keeper'], 'is_builtin' => true],
        ['name' => 'Seller', 'base_role' => 'seller', 'permissions' => Permissions::DEFAULTS['seller'], 'is_builtin' => true],
    ]);

    $methods = BusinessContext::run($business, fn () => PaymentMethod::orderBy('sort_order')->get(['code', 'name', 'type', 'is_active', 'sort_order'])->toArray());
    expect($methods)->toBe([
        ['code' => 'nmb', 'name' => 'NMB', 'type' => 'bank', 'is_active' => true, 'sort_order' => 1],
        ['code' => 'airtel', 'name' => 'Airtel', 'type' => 'mobile_money', 'is_active' => true, 'sort_order' => 2],
        ['code' => 'vodacom', 'name' => 'Vodacom', 'type' => 'mobile_money', 'is_active' => true, 'sort_order' => 3],
        ['code' => 'tigo', 'name' => 'Tigo', 'type' => 'mobile_money', 'is_active' => true, 'sort_order' => 4],
        ['code' => 'cash', 'name' => 'Cash', 'type' => 'cash', 'is_active' => true, 'sort_order' => 5],
    ]);

    expect($admin->role)->toBe('admin')
        ->and($admin->role_id)->toBe(rmBuiltin('admin', $business->id)->id)
        ->and(Permissions::for($admin))->toBe(Permissions::keysForType('retail'));
});

it('seeds business defaults idempotently and only inside a business context', function () {
    [$business] = rmNewBusiness();
    BusinessContext::run($business, fn () => BusinessDefaults::seed());

    expect(BusinessContext::run($business, fn () => [Role::count(), PaymentMethod::count()]))->toBe([3, 5]);

    BusinessContext::set(null);
    try {
        expect(fn () => BusinessDefaults::seed())->toThrow(LogicException::class);
    } finally {
        BusinessContext::set(1);
    }
});
