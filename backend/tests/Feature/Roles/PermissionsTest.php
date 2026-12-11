<?php

use App\Models\Business;
use App\Models\Role;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

function permRoutedRequest(): Request
{
    $request = Request::create('/x');
    $request->setRouteResolver(fn () => new RoutingRoute('GET', 'x', []));
    app()->instance('request', $request);

    return $request;
}

function permBuiltin(string $base, int $businessId = 1): Role
{
    return BusinessContext::run($businessId, fn () => Role::where('base_role', $base)->where('is_builtin', true)->firstOrFail());
}

function permCustomRole(string $base, array $permissions, int $businessId = 1): Role
{
    return BusinessContext::run($businessId, fn () => Role::create([
        'name' => 'Custom '.uniqid(), 'base_role' => $base, 'permissions' => $permissions, 'is_builtin' => false,
    ]));
}

// ── Catalogue ───────────────────────────────────────────────────────────────

it('describes every key with a label, a group and allowed base roles', function () {
    expect(Permissions::ALL)->not->toBeEmpty();
    foreach (Permissions::ALL as $key => $def) {
        expect($key)->toMatch('/^[a-z_]+\.[a-z_]+$/')
            // fixed_by_base (Task 4) only where it is true.
            // types (Vehicle V1 Task 4): the business types the key belongs to.
            ->and(array_keys($def))->toBe(isset($def['fixed_by_base']) ? ['label', 'group', 'allowed_bases', 'fixed_by_base', 'types'] : ['label', 'group', 'allowed_bases', 'types'], $key)
            ->and($def['fixed_by_base'] ?? true)->toBeTrue()
            ->and($def['label'])->toBeString()->not->toBe('')
            ->and(Permissions::GROUPS)->toContain($def['group'])
            ->and($def['allowed_bases'])->not->toBeEmpty()
            ->and(array_values(array_intersect(Role::BASE_ROLES, $def['allowed_bases'])))->toBe($def['allowed_bases'], $key)
            ->and($def['allowed_bases'])->toContain('admin');
    }
});

it('keeps whole-business keys on the admin base only', function () {
    foreach (['roles.manage', 'users.manage', 'settings.manage', 'bank.manage', 'reports.sales', 'reports.insights',
        'dashboard.business', 'stock.adjust', 'purchases.correct', 'reconciliations.verify'] as $key) {
        expect(Permissions::ALL[$key]['allowed_bases'])->toBe(['admin'], $key);
    }
});

it('has defaults within allowed_bases, admin holding every key', function () {
    expect(array_keys(Permissions::DEFAULTS))->toBe(Role::BASE_ROLES)
        ->and(Permissions::DEFAULTS['admin'])->toBe(array_keys(Permissions::ALL));

    foreach (Permissions::DEFAULTS as $base => $keys) {
        expect($keys)->toBe(array_values(array_unique($keys)));
        foreach ($keys as $key) {
            expect(Permissions::ALL)->toHaveKey($key);
            expect(Permissions::ALL[$key]['allowed_bases'])->toContain($base);
        }
        // In catalogue order.
        expect($keys)->toBe(array_values(array_intersect(array_keys(Permissions::ALL), $keys)));
    }
});

it('lists the keys a base may be granted', function () {
    expect(Permissions::allowedFor('admin'))->toBe(array_keys(Permissions::ALL))
        ->and(Permissions::allowedFor('seller'))->not->toContain('users.manage')
        ->and(Permissions::allowedFor('seller'))->toContain('sales.revert')
        ->and(Permissions::allowedFor('store_keeper'))->toContain('distributions.create')
        ->and(Permissions::allowedFor('nobody'))->toBe([]);
});

// ── for() / has() ───────────────────────────────────────────────────────────

it('gives the built-in Administrator every key, whatever it stores', function () {
    $admin = User::factory()->admin()->create();
    expect(permBuiltin('admin')->permissions)->toBe([])
        // Every key of its business's type (business 1 is retail).
        ->and(Permissions::for($admin))->toBe(Permissions::keysForType('retail'))
        ->and($admin->hasPermission('roles.manage'))->toBeTrue();
});

it('gives the built-in Store Keeper and Seller their defaults', function () {
    $keeper = User::factory()->storeKeeper()->create();
    $seller = User::factory()->seller()->create();

    expect(Permissions::for($keeper))->toBe(Permissions::DEFAULTS['store_keeper'])
        ->and(Permissions::for($seller))->toBe(Permissions::DEFAULTS['seller'])
        ->and($seller->hasPermission('sales.record'))->toBeTrue()
        ->and($seller->hasPermission('sales.revert'))->toBeFalse()
        ->and(Permissions::has($keeper, 'distributions.create'))->toBeTrue()
        ->and(Permissions::has($keeper, 'sales.record'))->toBeFalse();
});

it("grants a custom role's keys, dropping unknown keys and keys outside its base", function () {
    $role = permCustomRole('seller', ['sales.record', 'sales.revert', 'users.manage', 'nope.nothing']);
    $seller = User::factory()->seller()->create(['role_id' => $role->id]);

    expect(Permissions::for($seller))->toBe(['sales.record', 'sales.revert'])
        ->and($seller->hasPermission('users.manage'))->toBeFalse();

    // An admin-based custom role is not the built-in: it has what it stores.
    $adminish = permCustomRole('admin', ['news.manage']);
    expect(Permissions::for(User::factory()->admin()->create(['role_id' => $adminish->id])))->toBe(['news.manage']);
});

it('gives the super admin every key, but no business-side permission check passes for them', function () {
    $super = User::factory()->superAdmin()->create();
    expect(Permissions::for($super))->toBe(array_keys(Permissions::ALL))
        ->and(Permissions::has($super, 'settings.manage'))->toBeTrue()
        // Task 3: in-code checks (hasPermission) refuse a user without a business, as the role checks did.
        ->and($super->hasPermission('settings.manage'))->toBeFalse();
});

it('reads the role outside the business context (platform requests)', function () {
    $seller = User::factory()->seller()->create();
    BusinessContext::set(null);
    DB::statement("SELECT set_config('app.role', 'super_admin', false)");

    expect(Permissions::for($seller))->toBe(Permissions::DEFAULTS['seller'])
        ->and(DB::selectOne("SELECT current_setting('app.role', true) AS r")->r)->toBe('super_admin');
});

it('refuses an unknown key loudly', function () {
    expect(fn () => Permissions::has(User::factory()->admin()->create(), 'sales.typo'))
        ->toThrow(InvalidArgumentException::class, 'sales.typo');
});

it('memoises per request and user, and forgets on demand', function () {
    $request = permRoutedRequest();
    $role = permCustomRole('seller', ['sales.record']);
    $seller = User::factory()->seller()->create(['role_id' => $role->id]);
    $other = User::factory()->seller()->create();

    expect(Permissions::for($seller))->toBe(['sales.record']);
    BusinessContext::run(1, fn () => $role->update(['permissions' => ['sales.record', 'sales.discount']]));
    expect(Permissions::for($seller))->toBe(['sales.record'])
        ->and(Permissions::for($other))->toBe(Permissions::DEFAULTS['seller']);

    Permissions::forget($other);
    expect(Permissions::for($seller))->toBe(['sales.record']);

    Permissions::forget($seller);
    expect(Permissions::for($seller))->toBe(['sales.record', 'sales.discount']);

    BusinessContext::run(1, fn () => $role->update(['permissions' => []]));
    Permissions::forget();
    expect(Permissions::for($seller))->toBe([])
        ->and($request->attributes->has(Permissions::ATTRIBUTE))->toBeTrue();
});

it('does not memoise outside an HTTP request', function () {
    app()->instance('request', Request::create('/x'));
    $role = permCustomRole('seller', ['sales.record']);
    $seller = User::factory()->seller()->create(['role_id' => $role->id]);

    expect(Permissions::for($seller))->toBe(['sales.record']);
    BusinessContext::run(1, fn () => $role->update(['permissions' => ['sales.discount']]));
    expect(Permissions::for($seller))->toBe(['sales.discount'])
        ->and(request()->attributes->has(Permissions::ATTRIBUTE))->toBeFalse();
});

// ── Middleware ──────────────────────────────────────────────────────────────

function permTestRoute(): string
{
    Route::middleware(['api', 'auth:sanctum', 'business-access', 'permission:sales.revert'])
        ->get('/api/v1/__permission-test', fn () => response()->json(['ok' => true]));

    return '/api/v1/__permission-test';
}

it('refuses a user without the permission with 403 permission_denied', function () {
    $uri = permTestRoute();
    Sanctum::actingAs(User::factory()->seller()->create());

    $res = $this->getJson($uri)->assertStatus(403);
    expect($res->json())->toBe([
        'code' => 'permission_denied', 'permission' => 'sales.revert',
        'message' => "You don't have permission to do this.",
    ]);
});

it('lets a user with the permission through', function () {
    $uri = permTestRoute();
    Sanctum::actingAs(User::factory()->admin()->create());
    $this->getJson($uri)->assertOk()->assertJson(['ok' => true]);

    app('auth')->forgetGuards();
    Sanctum::actingAs(User::factory()->seller()->create(['role_id' => permCustomRole('seller', ['sales.revert'])->id]));
    $this->getJson($uri)->assertOk();
});

it('lets the super admin through, as the plan gates do', function () {
    $uri = permTestRoute();
    Sanctum::actingAs(User::factory()->superAdmin()->create());
    $this->getJson($uri)->assertOk();
});

// ── Seeded built-ins ────────────────────────────────────────────────────────

it('stores the defaults on every existing built-in Store Keeper and Seller, and [] on Administrator', function () {
    $owner = DB::connection('pgsql_owner');
    foreach ($owner->table('roles')->where('is_builtin', true)->get() as $role) {
        $expected = $role->base_role === 'admin' ? [] : Permissions::DEFAULTS[$role->base_role];
        expect(json_decode($role->permissions, true))->toBe($expected, "business {$role->business_id} {$role->base_role}");
    }
});

it('creates the built-ins of a new business with the defaults', function () {
    $b = Business::create(['name' => 'Perm Biz', 'slug' => 'perm-'.uniqid(), 'owner_name' => 'O', 'industry' => 'retail']);
    expect(DB::connection('pgsql_owner')->table('roles')->where('business_id', $b->id)->count())->toBe(0);

    BusinessContext::run($b, fn () => User::factory()->seller()->create(['business_id' => $b->id]));
    $roles = BusinessContext::run($b, fn () => Role::where('is_builtin', true)->get()->keyBy('base_role'));
    expect($roles->keys()->all())->toBe(['seller'])
        ->and($roles['seller']->permissions)->toBe(Permissions::DEFAULTS['seller']);

    $keeper = BusinessContext::run($b, fn () => User::factory()->storeKeeper()->create(['business_id' => $b->id]));
    $admin = BusinessContext::run($b, fn () => User::factory()->admin()->create(['business_id' => $b->id]));
    $roles = BusinessContext::run($b, fn () => Role::where('is_builtin', true)->get()->keyBy('base_role'));
    expect($roles['store_keeper']->permissions)->toBe(Permissions::DEFAULTS['store_keeper'])
        ->and($roles['admin']->permissions)->toBe([])
        ->and(Permissions::for($keeper))->toBe(Permissions::DEFAULTS['store_keeper'])
        ->and(Permissions::for($admin))->toBe(Permissions::keysForType('retail'));
});

// ── /auth/me ────────────────────────────────────────────────────────────────

it('exposes permissions and the role on /me', function () {
    $role = permCustomRole('seller', ['sales.record', 'sales.revert']);
    $seller = User::factory()->seller()->create(['role_id' => $role->id]);
    Sanctum::actingAs($seller);

    $data = $this->getJson('/api/v1/auth/me')->assertOk()->json('data');
    expect($data['role'])->toBe('seller')
        ->and($data['permissions'])->toBe(['sales.record', 'sales.revert'])
        ->and($data['custom_role'])->toBe(['id' => $role->id, 'name' => $role->name, 'base_role' => 'seller']);

    app('auth')->forgetGuards();
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);
    $data = $this->getJson('/api/v1/auth/me')->assertOk()->json('data');
    expect($data['permissions'])->toBe(Permissions::keysForType('retail'))
        ->and($data['custom_role'])->toBe(['id' => permBuiltin('admin')->id, 'name' => 'Administrator', 'base_role' => 'admin']);
});

it('gives the super admin no role on /me', function () {
    Sanctum::actingAs(User::factory()->superAdmin()->create());
    $data = $this->getJson('/api/v1/auth/me')->assertOk()->json('data');
    expect($data['custom_role'])->toBeNull()
        ->and($data['permissions'])->toBe(array_keys(Permissions::ALL));
});
