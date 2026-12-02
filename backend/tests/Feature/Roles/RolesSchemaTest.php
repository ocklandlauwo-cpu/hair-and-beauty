<?php

use App\Models\Business;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function rolesSchemaBusiness(): Business
{
    return Business::create(['name' => 'Roles Biz', 'slug' => 'roles-biz-'.uniqid(), 'owner_name' => 'Owner', 'industry' => 'retail']);
}

test('every existing business has the three built-in roles and five payment methods', function () {
    $owner = DB::connection('pgsql_owner');

    foreach ($owner->table('businesses')->pluck('id') as $businessId) {
        $roles = $owner->table('roles')->where('business_id', $businessId)->where('is_builtin', true)->orderBy('base_role')->pluck('base_role')->all();
        expect($roles)->toBe(['admin', 'seller', 'store_keeper'], "business {$businessId} built-in roles");

        $methods = $owner->table('payment_methods')->where('business_id', $businessId)->orderBy('sort_order')->pluck('code')->all();
        expect($methods)->toBe(['nmb', 'airtel', 'vodacom', 'tigo', 'cash'], "business {$businessId} payment methods");
    }
});

test('every business user has a role_id whose base role matches users.role', function () {
    $bad = DB::connection('pgsql_owner')->select('
        SELECT u.id FROM users u LEFT JOIN roles r ON r.id = u.role_id AND r.business_id = u.business_id
        WHERE u.role <> ? AND (r.id IS NULL OR r.base_role <> u.role)
    ', ['super_admin']);
    expect($bad)->toBeEmpty();
});

test('a new user without role_id is resolved to the built-in role of its base role', function () {
    $user = User::factory()->seller()->create(['business_id' => 1]);

    $role = Role::find($user->fresh()->role_id);
    expect($role->base_role)->toBe('seller')->and($role->is_builtin)->toBeTrue()
        ->and($user->fresh()->customRole->id)->toBe($role->id)
        ->and($user->role)->toBe('seller');

    // A business created by a test has no roles yet; they are created on demand.
    $b = rolesSchemaBusiness();
    BusinessContext::run($b, function () use ($b) {
        $u = User::factory()->admin()->create(['business_id' => $b->id]);
        expect($u->fresh()->customRole->business_id)->toBe($b->id)
            ->and($u->fresh()->customRole->base_role)->toBe('admin');
    });
});

test('a user role must match the base role of its role_id', function () {
    $adminRole = Role::where('base_role', 'admin')->where('is_builtin', true)->first();

    expect(fn () => DB::transaction(fn () => User::factory()->seller()->create(['business_id' => 1, 'role_id' => $adminRole->id])))
        ->toThrow(QueryException::class, 'base role');
});

test('a role_id from another business fails on the composite foreign key', function () {
    $b = rolesSchemaBusiness();
    $foreign = BusinessContext::run($b, fn () => Role::create(['name' => 'Foreign', 'base_role' => 'seller', 'permissions' => []]));

    $user = User::factory()->seller()->create(['business_id' => 1]);

    expect(fn () => DB::transaction(fn () => DB::table('users')->where('id', $user->id)->update(['role_id' => $foreign->id])))
        ->toThrow(QueryException::class, 'foreign key');
});

test('non super_admin users must have a role_id; a super_admin does not need one', function () {
    $user = User::factory()->seller()->create(['business_id' => 1]);

    // The trigger would refill a NULL role_id on the same connection, so check the CHECK directly.
    $check = DB::connection('pgsql_owner')->selectOne("
        SELECT pg_get_constraintdef(oid) AS d FROM pg_constraint WHERE conname = 'users_role_id_required_check'
    ");
    expect($check->d)->toContain('super_admin')->and($check->d)->toContain('role_id IS NOT NULL');

    $sa = User::factory()->superAdmin()->create();
    expect($sa->fresh()->role_id)->toBeNull();
});

test('role names are unique per business ignoring case, and base_role is constrained', function () {
    Role::create(['name' => 'Cashier', 'base_role' => 'seller', 'permissions' => ['sales.create']]);

    expect(fn () => DB::transaction(fn () => Role::create(['name' => 'cashier', 'base_role' => 'seller', 'permissions' => []])))
        ->toThrow(QueryException::class, 'unique');
    expect(fn () => DB::transaction(fn () => Role::create(['name' => 'Odd', 'base_role' => 'super_admin', 'permissions' => []])))
        ->toThrow(QueryException::class, 'check');

    // The same name is fine in another business.
    $b = rolesSchemaBusiness();
    $other = BusinessContext::run($b, fn () => Role::create(['name' => 'Cashier', 'base_role' => 'seller', 'permissions' => []]));
    expect($other->business_id)->toBe($b->id);

    expect(Role::where('name', 'Cashier')->first()->permissions)->toBe(['sales.create']);
});

test('roles and payment methods are invisible to another business and writable only by admins', function () {
    $b = rolesSchemaBusiness();
    expect(BusinessContext::run($b, fn () => Role::where('business_id', 1)->count()))->toBe(0)
        ->and(BusinessContext::run($b, fn () => PaymentMethod::where('business_id', 1)->count()))->toBe(0);

    BusinessContext::run(1, function () {
        expect(Role::count())->toBeGreaterThanOrEqual(3)
            ->and(PaymentMethod::count())->toBeGreaterThanOrEqual(5);
        expect(fn () => DB::transaction(fn () => Role::create(['name' => 'Nope', 'base_role' => 'seller', 'permissions' => []])))
            ->toThrow(QueryException::class, 'row-level security');
        expect(fn () => DB::transaction(fn () => PaymentMethod::create(['code' => 'x1', 'name' => 'X', 'type' => 'cash', 'sort_order' => 9])))
            ->toThrow(QueryException::class, 'row-level security');
    }, 'seller');
});

test('payment method code is unique per business, type is constrained, and sales accept any code', function () {
    expect(fn () => DB::transaction(fn () => PaymentMethod::create(['code' => 'cash', 'name' => 'Again', 'type' => 'cash', 'sort_order' => 9])))
        ->toThrow(QueryException::class, 'unique');
    expect(fn () => DB::transaction(fn () => PaymentMethod::create(['code' => 'crypto', 'name' => 'Crypto', 'type' => 'magic', 'sort_order' => 9])))
        ->toThrow(QueryException::class, 'check');

    $exists = DB::connection('pgsql_owner')->selectOne("SELECT 1 AS x FROM pg_constraint WHERE conname = 'sales_payment_method_check'");
    expect($exists)->toBeNull();

    $m = PaymentMethod::create(['code' => 'halopesa', 'name' => 'HaloPesa', 'type' => 'mobile_money', 'sort_order' => 6]);
    expect($m->fresh()->is_active)->toBeTrue();
});

test('the spatie roles table was renamed so roles is the tenant table', function () {
    $owner = DB::connection('pgsql_owner');
    expect($owner->selectOne("SELECT to_regclass('public.spatie_roles') AS r")->r)->not->toBeNull()
        ->and(config('permission.table_names.roles'))->toBe('spatie_roles');
});

test('the five payment methods are seeded with exact code, name, type and order', function () {
    $rows = DB::connection('pgsql_owner')->table('payment_methods')->where('business_id', 1)->orderBy('sort_order')
        ->get(['code', 'name', 'type'])->map(fn ($r) => [$r->code, $r->name, $r->type])->all();

    expect($rows)->toBe([
        ['nmb', 'NMB', 'bank'],
        ['airtel', 'Airtel', 'mobile_money'],
        ['vodacom', 'Vodacom', 'mobile_money'],
        ['tigo', 'Tigo', 'mobile_money'],
        ['cash', 'Cash', 'cash'],
    ]);
});
