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

function permChkPinBusiness(): void
{
    DB::table('businesses')->where('id', 1)->update([
        'is_active' => true,
        'plan_id' => Plan::where('code', 'professional')->value('id'),
        'modules' => json_encode(Business::MODULES),
        'trial_ends_at' => now()->addDays(30)->toDateString(),
        'settings' => DB::raw("COALESCE(settings, '{}'::jsonb) - 'direct_purchase_roles'"),
    ]);
}

function permChkShop(): int
{
    return BusinessContext::run(1, fn () => DB::table('locations')->insertGetId([
        'name' => 'Perm Shop '.uniqid(), 'type' => 'shop', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));
}

/** A non-builtin role in business 1 on $base with $permissions. */
function permChkCustomRole(string $base, array $permissions): Role
{
    return BusinessContext::run(1, fn () => Role::create([
        'name' => 'Custom '.uniqid(), 'base_role' => $base, 'permissions' => $permissions, 'is_builtin' => false,
    ]));
}

function permChkSeller(int $shop, ?Role $role = null): User
{
    $attrs = ['business_id' => 1, 'location_id' => $shop];
    if ($role !== null) {
        $attrs['role_id'] = $role->id;
    }

    return User::factory()->seller()->create($attrs);
}

function permChkSale(int $shop, int $sellerId): int
{
    return BusinessContext::run(1, fn () => DB::table('sales')->insertGetId([
        'location_id' => $shop, 'sold_by' => $sellerId, 'payment_method' => 'cash', 'total_amount' => 150,
        'discount_amount' => 0, 'is_reverted' => false, 'sale_date' => now()->toDateString(),
        'created_at' => now(), 'updated_at' => now(),
    ]));
}

beforeEach(function () {
    permChkPinBusiness();
    Permissions::forget();
});

// ── Custom Seller-based roles ───────────────────────────────────────────────

it('lets a custom Seller-based role with sales.revert revert a sale in its own shop', function () {
    $shop = permChkShop();
    $role = permChkCustomRole('seller', [...Permissions::DEFAULTS['seller'], 'sales.revert']);
    $seller = permChkSeller($shop, $role);
    expect((int) $seller->fresh()->role_id)->toBe($role->id);
    $sale = permChkSale($shop, $seller->id);

    Sanctum::actingAs($seller);
    $this->postJson("/api/v1/sales/{$sale}/revert", ['reason' => 'Wrong item rung up'])
        ->assertOk()
        ->assertJsonPath('data.is_reverted', true)
        ->assertJsonPath('data.reverted_by', $seller->id);
});

it('refuses the plain built-in Seller a sale revert', function () {
    $shop = permChkShop();
    $seller = permChkSeller($shop);
    $sale = permChkSale($shop, $seller->id);

    Sanctum::actingAs($seller);
    $this->postJson("/api/v1/sales/{$sale}/revert", ['reason' => 'Wrong item rung up'])->assertForbidden();
    expect(BusinessContext::run(1, fn () => DB::table('sales')->where('id', $sale)->value('is_reverted')))->toBeFalse();
});

it('refuses a custom Seller-based role a sale revert in another shop', function () {
    $shop = permChkShop();
    $other = permChkShop();
    $role = permChkCustomRole('seller', [...Permissions::DEFAULTS['seller'], 'sales.revert']);
    $seller = permChkSeller($shop, $role);
    $sale = permChkSale($other, permChkSeller($other)->id);

    Sanctum::actingAs($seller);
    // RLS hides the other shop's sale (404) or the own-shop rule refuses it (403): never reverted.
    $status = $this->postJson("/api/v1/sales/{$sale}/revert", ['reason' => 'Wrong item rung up'])->status();
    expect($status)->toBeIn([403, 404]);
    expect(BusinessContext::run(1, fn () => DB::table('sales')->where('id', $sale)->value('is_reverted')))->toBeFalse();
});

it('refuses a custom Seller-based role without sales.record a sale', function () {
    $shop = permChkShop();
    $keys = array_values(array_diff(Permissions::DEFAULTS['seller'], ['sales.record']));
    $seller = permChkSeller($shop, permChkCustomRole('seller', $keys));

    Sanctum::actingAs($seller);
    $this->postJson('/api/v1/sales', [])->assertForbidden();

    // The built-in Seller gets past authorization to validation.
    app('auth')->forgetGuards();
    Sanctum::actingAs(permChkSeller($shop));
    $this->postJson('/api/v1/sales', [])->assertUnprocessable();
});

// ── Product prices need products.set_prices ─────────────────────────────────

function permChkProduct(): int
{
    return BusinessContext::run(1, function () {
        $category = DB::table('categories')->insertGetId(['name' => 'Perm Category '.uniqid(), 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('products')->insertGetId([
            'category_id' => $category, 'name' => 'Perm Product '.uniqid(), 'wholesale_price' => 100, 'retail_price' => 150,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    });
}

/** An admin-based user on a custom role holding products.manage but not products.set_prices. */
function permChkCatalogueEditor(): User
{
    $role = permChkCustomRole('admin', ['products.manage', 'categories.manage']);

    return User::factory()->admin()->create(['business_id' => 1, 'role_id' => $role->id]);
}

it('refuses price fields on a product update without products.set_prices', function () {
    $product = permChkProduct();
    Sanctum::actingAs(permChkCatalogueEditor());

    foreach (['retail_price' => 999, 'wholesale_price' => 1, 'wholesale_threshold' => 3] as $field => $value) {
        $this->patchJson("/api/v1/products/{$product}", [$field => $value])
            ->assertForbidden()
            ->assertJsonPath('code', 'permission_denied')
            ->assertJsonPath('permission', 'products.set_prices');
    }

    $row = BusinessContext::run(1, fn () => DB::table('products')->where('id', $product)->first());
    expect((float) $row->retail_price)->toBe(150.0)->and((float) $row->wholesale_price)->toBe(100.0);
});

it('lets products.manage without products.set_prices rename a product', function () {
    $product = permChkProduct();
    Sanctum::actingAs(permChkCatalogueEditor());

    $this->patchJson("/api/v1/products/{$product}", ['name' => 'Renamed '.uniqid()])
        ->assertOk()
        ->assertJsonPath('data.retail_price', '150.00');
});

it('refuses creating a product without products.set_prices (prices are required)', function () {
    $category = BusinessContext::run(1, fn () => DB::table('categories')->insertGetId(['name' => 'Perm Category '.uniqid(), 'created_at' => now(), 'updated_at' => now()]));
    Sanctum::actingAs(permChkCatalogueEditor());

    $this->postJson('/api/v1/products', [])
        ->assertForbidden()->assertJsonPath('permission', 'products.set_prices');
    $this->postJson('/api/v1/products', ['category_id' => $category, 'name' => 'New '.uniqid(), 'wholesale_price' => 1, 'retail_price' => 2])
        ->assertForbidden()->assertJsonPath('permission', 'products.set_prices');
});

it('lets the built-in Administrator set product prices', function () {
    $product = permChkProduct();
    Sanctum::actingAs(User::factory()->admin()->create(['business_id' => 1]));

    $this->patchJson("/api/v1/products/{$product}", ['retail_price' => 175])
        ->assertOk()->assertJsonPath('data.retail_price', '175.00');
});

// ── Matrix blind spots, pinned at the policy level ──────────────────────────

/** @return array<string, User> the three built-in base-role users in business 1 */
function permChkBuiltins(): array
{
    $shop = permChkShop();

    return [
        'admin' => User::factory()->admin()->create(['business_id' => 1]),
        'store_keeper' => User::factory()->storeKeeper()->create(['business_id' => 1, 'location_id' => null]),
        'seller' => permChkSeller($shop),
    ];
}

it('keeps BankPolicy delete for the admin only', function () {
    $users = permChkBuiltins();
    $deposit = new \App\Models\BankDeposit;

    expect(\Illuminate\Support\Facades\Gate::forUser($users['admin'])->allows('delete', $deposit))->toBeTrue()
        ->and(\Illuminate\Support\Facades\Gate::forUser($users['store_keeper'])->allows('delete', $deposit))->toBeFalse()
        ->and(\Illuminate\Support\Facades\Gate::forUser($users['seller'])->allows('delete', $deposit))->toBeFalse();
});

it('keeps PurchasePolicy view for the admin and store keeper, not the seller', function () {
    $users = permChkBuiltins();
    $purchase = new \App\Models\Purchase;

    expect(\Illuminate\Support\Facades\Gate::forUser($users['admin'])->allows('view', $purchase))->toBeTrue()
        ->and(\Illuminate\Support\Facades\Gate::forUser($users['store_keeper'])->allows('view', $purchase))->toBeTrue()
        ->and(\Illuminate\Support\Facades\Gate::forUser($users['seller'])->allows('view', $purchase))->toBeFalse();
});

it('keeps ProductPolicy delete for the admin only, and lets the admin reach DELETE products', function () {
    $users = permChkBuiltins();
    $product = new \App\Models\Product;

    expect(\Illuminate\Support\Facades\Gate::forUser($users['admin'])->allows('delete', $product))->toBeTrue()
        ->and(\Illuminate\Support\Facades\Gate::forUser($users['store_keeper'])->allows('delete', $product))->toBeFalse()
        ->and(\Illuminate\Support\Facades\Gate::forUser($users['seller'])->allows('delete', $product))->toBeFalse();

    $id = permChkProduct();
    Sanctum::actingAs($users['admin']);
    DB::beginTransaction();
    try {
        $status = $this->deleteJson("/api/v1/products/{$id}")->status();
    } finally {
        DB::rollBack();
    }
    expect($status)->not->toBe(403);
});

it('lets the admin past the purchases-by-month check and refuses the others', function () {
    $users = permChkBuiltins();

    expect($users['admin']->hasPermission('reports.insights'))->toBeTrue()
        ->and($users['store_keeper']->hasPermission('reports.insights'))->toBeFalse()
        ->and($users['seller']->hasPermission('reports.insights'))->toBeFalse();

    Sanctum::actingAs($users['admin']);
    DB::beginTransaction();
    try {
        $status = $this->getJson('/api/v1/charts/purchases-by-month')->status();
    } finally {
        DB::rollBack();
    }
    expect($status)->not->toBe(403);

    app('auth')->forgetGuards();
    Sanctum::actingAs($users['store_keeper']);
    $this->getJson('/api/v1/charts/purchases-by-month')->assertForbidden();
});

// ── No escalation through user management ───────────────────────────────────

/** An admin-based user on a custom role with users.manage and the Seller defaults, without roles.manage. */
function permChkUserManager(): User
{
    $role = permChkCustomRole('admin', ['users.manage', ...Permissions::DEFAULTS['seller']]);

    return User::factory()->admin()->create(['business_id' => 1, 'role_id' => $role->id]);
}

function permChkNewUser(string $role, ?int $shop = null): array
{
    return [
        'name' => 'Perm User', 'email' => 'perm.'.uniqid().'@example.com', 'password' => 'password123',
        'role' => $role, 'location_id' => $shop,
    ];
}

it('lets a user manager create a seller whose permissions they hold', function () {
    $shop = permChkShop();
    Sanctum::actingAs(permChkUserManager());

    $this->postJson('/api/v1/users', permChkNewUser('seller', $shop))
        ->assertCreated()->assertJsonPath('data.role', 'seller');
});

it('refuses a user manager without roles.manage creating an admin or a store keeper', function () {
    Sanctum::actingAs(permChkUserManager());

    $this->postJson('/api/v1/users', permChkNewUser('admin'))
        ->assertForbidden()->assertJsonPath('code', 'permission_denied');
    $this->postJson('/api/v1/users', permChkNewUser('store_keeper'))
        ->assertForbidden()->assertJsonPath('code', 'permission_denied');
});

it('refuses a user manager promoting a seller to admin', function () {
    $shop = permChkShop();
    $seller = permChkSeller($shop);
    Sanctum::actingAs(permChkUserManager());

    $this->patchJson("/api/v1/users/{$seller->id}", ['role' => 'admin'])
        ->assertForbidden()->assertJsonPath('code', 'permission_denied');
    expect($seller->fresh()->role)->toBe('seller');

    // A change that keeps the seller within the manager's permissions is allowed.
    $this->patchJson("/api/v1/users/{$seller->id}", ['name' => 'Renamed Seller'])->assertOk();
});

it('refuses a user manager changing an Administrator (password, email, active flag)', function () {
    $admin = User::factory()->admin()->create(['business_id' => 1]);
    $hash = $admin->fresh()->password;
    Sanctum::actingAs(permChkUserManager());

    foreach ([['password' => 'newpassword123'], ['email' => 'taken.'.uniqid().'@example.com'], ['is_active' => false]] as $body) {
        $this->patchJson("/api/v1/users/{$admin->id}", $body)
            ->assertForbidden()->assertJsonPath('code', 'permission_denied');
    }
    expect($admin->fresh()->password)->toBe($hash)->and($admin->fresh()->is_active)->toBeTrue();
});

it('lets the built-in Administrator create an admin and change another Administrator', function () {
    $other = User::factory()->admin()->create(['business_id' => 1]);
    Sanctum::actingAs(User::factory()->admin()->create(['business_id' => 1]));

    $this->postJson('/api/v1/users', permChkNewUser('admin'))->assertCreated();
    $this->patchJson("/api/v1/users/{$other->id}", ['name' => 'Other Admin'])->assertOk();
});

it('checks coverage with Permissions::covers and forBuiltinBase', function () {
    $manager = permChkUserManager();

    expect(Permissions::covers($manager, Permissions::forBuiltinBase(1, 'seller')))->toBeTrue()
        ->and(Permissions::covers($manager, Permissions::forBuiltinBase(1, 'admin')))->toBeFalse()
        ->and(Permissions::forBuiltinBase(1, 'admin'))->toBe(Permissions::keysForType('retail'))
        ->and(Permissions::missing($manager, ['users.manage', 'roles.manage']))->toBe(['roles.manage']);
});

// ── Fix round 1: discounts, price overrides, purchases, P&L, unchanged role ─

/** A shop with a stocked product (retail 12000, wholesale 8000 from 12 units, cost 6000). */
function permChkStockedProduct(int $shop, int $sellerId): int
{
    return BusinessContext::run(1, function () use ($shop, $sellerId) {
        $category = DB::table('categories')->insertGetId(['name' => 'Perm Category '.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
        $product = DB::table('products')->insertGetId([
            'category_id' => $category, 'name' => 'Perm Product '.uniqid(),
            'wholesale_price' => 8000, 'retail_price' => 12000, 'wholesale_threshold' => 12, 'latest_cost' => 6000,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stock_movements')->insert([
            'product_id' => $product, 'location_id' => $shop, 'movement_type' => 'distribution_in', 'quantity' => 50,
            'reference_type' => 'distribution', 'reference_id' => 1, 'unit_cost' => 6000, 'performed_by' => $sellerId, 'created_at' => now(),
        ]);

        return $product;
    });
}

function permChkSaleBody(int $product, int $quantity, array $extra = [], array $item = []): array
{
    return [
        'payment_method' => 'cash', 'sale_date' => now()->toDateString(),
        'items' => [['product_id' => $product, 'quantity' => $quantity, ...$item]],
        ...$extra,
    ];
}

it('refuses a discount to a custom Seller-based role without sales.discount, but lets it sell', function () {
    $shop = permChkShop();
    $seller = permChkSeller($shop, permChkCustomRole('seller', array_values(array_diff(Permissions::DEFAULTS['seller'], ['sales.discount']))));
    $product = permChkStockedProduct($shop, $seller->id);
    Sanctum::actingAs($seller);

    $this->postJson('/api/v1/sales', permChkSaleBody($product, 2, ['discount_amount' => 500]))
        ->assertForbidden()->assertJsonPath('code', 'permission_denied')->assertJsonPath('permission', 'sales.discount');
    $this->postJson('/api/v1/sales', permChkSaleBody($product, 2, ['discount_amount' => 0]))
        ->assertCreated()->assertJsonPath('data.total_amount', '24000.00');
});

it('lets the built-in Seller give a discount and override a price', function () {
    $shop = permChkShop();
    $seller = permChkSeller($shop);
    $product = permChkStockedProduct($shop, $seller->id);
    Sanctum::actingAs($seller);

    $this->postJson('/api/v1/sales', permChkSaleBody($product, 2, ['discount_amount' => 500], ['unit_price' => 11000]))
        ->assertCreated()->assertJsonPath('data.total_amount', '21500.00');
});

it('refuses a changed unit price to a custom Seller-based role without sales.price_override', function () {
    $shop = permChkShop();
    $seller = permChkSeller($shop, permChkCustomRole('seller', array_values(array_diff(Permissions::DEFAULTS['seller'], ['sales.price_override']))));
    $product = permChkStockedProduct($shop, $seller->id);
    Sanctum::actingAs($seller);

    $this->postJson('/api/v1/sales', permChkSaleBody($product, 2, [], ['unit_price' => 11000]))
        ->assertForbidden()->assertJsonPath('permission', 'sales.price_override');
    // 12 units reach the wholesale tier: the retail price is a change there.
    $this->postJson('/api/v1/sales', permChkSaleBody($product, 12, [], ['unit_price' => 12000]))
        ->assertForbidden()->assertJsonPath('permission', 'sales.price_override');

    // The tier price itself is not an override.
    $this->postJson('/api/v1/sales', permChkSaleBody($product, 2, [], ['unit_price' => 12000]))
        ->assertCreated()->assertJsonPath('data.total_amount', '24000.00');
    $this->postJson('/api/v1/sales', permChkSaleBody($product, 12, [], ['unit_price' => '8000.00']))
        ->assertCreated()->assertJsonPath('data.total_amount', '96000.00');
});

it('refuses store and shop purchases to a custom admin-based role without purchases.record', function () {
    $shop = permChkShop();
    $product = permChkProduct();
    $body = fn (?int $location) => [
        'location_id' => $location, 'purchase_date' => now()->toDateString(),
        'items' => [['product_id' => $product, 'quantity' => 1, 'unit_cost' => 50]],
    ];

    Sanctum::actingAs(User::factory()->admin()->create(['business_id' => 1, 'role_id' => permChkCustomRole('admin', ['products.manage'])->id]));
    $this->postJson('/api/v1/purchases', $body(null))->assertForbidden();
    $this->postJson('/api/v1/purchases', $body($shop))->assertForbidden();

    // With purchases.record the same custom role receives into the shop (admin is in direct_purchase_roles).
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::factory()->admin()->create(['business_id' => 1, 'role_id' => permChkCustomRole('admin', ['purchases.record'])->id]));
    // An admin-based shop purchase goes through the store as a pending distribution to that shop.
    $this->postJson('/api/v1/purchases', $body($shop))->assertCreated()
        ->assertJsonPath('data.shop_location_id', $shop)
        ->assertJsonPath('data.pending_distribution', true);
});

it('refuses P&L to a custom role without reports.pnl', function () {
    $shop = permChkShop();
    $without = permChkSeller($shop, permChkCustomRole('seller', array_values(array_diff(Permissions::DEFAULTS['seller'], ['reports.pnl']))));

    Sanctum::actingAs($without);
    $this->getJson('/api/v1/reports/pnl')->assertForbidden()->assertJsonPath('permission', 'reports.pnl');

    app('auth')->forgetGuards();
    Sanctum::actingAs(permChkSeller($shop));
    $this->getJson('/api/v1/reports/pnl')->assertOk();
});

it('does not treat resending a user\'s current role as a role change', function () {
    $shop = permChkShop();
    // The target is on a narrow custom Seller-based role; the manager covers it but not the built-in Seller.
    $target = permChkSeller($shop, permChkCustomRole('seller', ['sales.record']));
    $manager = User::factory()->admin()->create(['business_id' => 1, 'role_id' => permChkCustomRole('admin', ['users.manage', 'sales.record'])->id]);
    Sanctum::actingAs($manager);

    $this->patchJson("/api/v1/users/{$target->id}", ['name' => 'Same Role', 'role' => 'seller'])->assertOk();
    $this->patchJson("/api/v1/users/{$target->id}", ['role' => 'store_keeper'])
        ->assertForbidden()->assertJsonPath('code', 'permission_denied');
});
