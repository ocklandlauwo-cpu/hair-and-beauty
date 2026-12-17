<?php

use App\Models\Business;
use App\Models\Category;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/** An inactive test plan (so it never becomes anyone's fallback) with small limits. */
function limPlan(int $shops = 1, int $users = 2, ?int $products = 2): Plan
{
    return Plan::create([
        'code' => 'lim-'.uniqid(), 'name' => 'Limits Test', 'monthly_price' => 999999, 'annual_price' => 0,
        'max_shops' => $shops, 'max_users' => $users, 'max_products' => $products,
        'sms_per_month' => 0, 'features' => [], 'is_active' => false,
    ]);
}

/** A business on $plan with a store, $shops active shops and $closed inactive shops. */
function limBusiness(Plan $plan, int $shops = 0, int $closed = 0): Business
{
    $b = Business::create([
        'name' => 'Lim Biz', 'slug' => 'lim-'.uniqid(), 'industry' => 'retail',
        'owner_name' => 'O', 'is_active' => true, 'modules' => [],
        'plan_id' => $plan->id, 'trial_ends_at' => now()->addDays(20)->toDateString(),
    ])->refresh();
    // Paid, so these tests see the plan's own limits (a trial is capped at the smallest plan; see TrialLimitsTest).
    SubscriptionEntry::create([
        'business_id' => $b->id, 'type' => 'subscription', 'plan_id' => $plan->id, 'billing_cycle' => 'monthly',
        'period_start' => now()->subDays(2)->toDateString(), 'period_end' => now()->addMonth()->toDateString(),
        'amount' => 1000, 'payment_method' => 'cash', 'paid_at' => now()->subDays(2)->toDateString(),
    ]);

    BusinessContext::run($b, function () use ($shops, $closed) {
        Location::create(['name' => 'Lim Store', 'type' => 'store', 'is_active' => true]);
        for ($i = 0; $i < $shops; $i++) {
            Location::create(['name' => "Lim Shop {$i}", 'type' => 'shop', 'is_active' => true]);
        }
        for ($i = 0; $i < $closed; $i++) {
            Location::create(['name' => "Lim Closed {$i}", 'type' => 'shop', 'is_active' => false]);
        }
    });

    return $b;
}

function limAdmin(Business $b): User
{
    return User::factory()->admin()->create(['business_id' => $b->id]);
}

function limAddon(Business $b, string $type, int $qty): SubscriptionEntry
{
    return SubscriptionEntry::create([
        'business_id' => $b->id, 'type' => 'addon', 'addon_type' => $type, 'addon_quantity' => $qty,
        'period_start' => now()->subDay()->toDateString(), 'period_end' => now()->addMonth()->toDateString(),
        'amount' => 1000, 'payment_method' => 'cash',
    ]);
}

function limReached(string $limit, int $max, int $used): array
{
    return [
        'code' => 'plan_limit_reached', 'limit' => $limit, 'max' => $max, 'used' => $used,
        'message' => "Your plan allows {$max} {$limit}. Contact Biashara Kidigit to add more.",
    ];
}

function limCategory(Business $b): int
{
    return BusinessContext::run($b, fn () => Category::create(['name' => 'Lim Cat '.uniqid()])->id);
}

function limProduct(int $category, string $name = 'Lim Product'): array
{
    return ['category_id' => $category, 'name' => $name.' '.uniqid(), 'wholesale_price' => 100, 'retail_price' => 150];
}

function limShopCount(Business $b): int
{
    return BusinessContext::run($b, fn () => Location::where('type', 'shop')->where('is_active', true)->count());
}

/**
 * True when another connection cannot take the limit lock on the business row right now.
 * FOR NO KEY UPDATE (like the app) so the FK share locks of rows inserted for the business don't count.
 */
function limRowLockedElsewhere(int $businessId): bool
{
    $other = DB::connection('pgsql_owner');
    $other->beginTransaction();
    try {
        $other->selectOne('SELECT id FROM businesses WHERE id = ? FOR NO KEY UPDATE NOWAIT', [$businessId]);

        return false;
    } catch (QueryException $e) {
        return str_contains($e->getMessage(), '55P03');
    } finally {
        $other->rollBack();
    }
}

// ── Shops ───────────────────────────────────────────────────────────────────

it('adds a shop below the limit and refuses one at the limit with the exact body', function () {
    $b = limBusiness(limPlan(shops: 2), shops: 1, closed: 3);
    Sanctum::actingAs(limAdmin($b));

    $this->postJson('/api/v1/locations', ['name' => 'Second'])->assertCreated();

    $this->postJson('/api/v1/locations', ['name' => 'Third'])
        ->assertStatus(422)->assertExactJson(limReached('shops', 2, 2));

    expect(limShopCount($b))->toBe(2);
});

it('does not let a business admin reactivate a shop through the location update', function () {
    $b = limBusiness(limPlan(shops: 1), shops: 1, closed: 1);
    Sanctum::actingAs(limAdmin($b));
    $closed = BusinessContext::run($b, fn () => Location::where('is_active', false)->value('id'));

    $this->patchJson("/api/v1/locations/{$closed}", ['geofence_lat' => -6.8, 'geofence_lng' => 39.28, 'is_active' => true])
        ->assertOk();

    expect(limShopCount($b))->toBe(1);
});

it('a branch add-on lifts the shop limit', function () {
    $b = limBusiness(limPlan(shops: 1), shops: 1);
    Sanctum::actingAs(limAdmin($b));
    $this->postJson('/api/v1/locations', ['name' => 'Blocked'])->assertStatus(422);

    limAddon($b, 'branch', 1);
    $this->postJson('/api/v1/locations', ['name' => 'Bought'])->assertCreated();
    $this->postJson('/api/v1/locations', ['name' => 'Too many'])
        ->assertStatus(422)->assertExactJson(limReached('shops', 2, 2));
});

// ── Users ───────────────────────────────────────────────────────────────────

it('refuses a new active user at the limit with the exact body, but allows an inactive one', function () {
    $b = limBusiness(limPlan(users: 2));
    Sanctum::actingAs(limAdmin($b));
    $user = fn (array $over = []) => $over + [
        'name' => 'Lim User', 'email' => 'lim-'.uniqid().'@test.com', 'password' => 'secret-pass', 'role' => 'seller',
    ];

    $this->postJson('/api/v1/users', $user())->assertCreated();
    $this->postJson('/api/v1/users', $user())
        ->assertStatus(422)->assertExactJson(limReached('users', 2, 2));
    $this->postJson('/api/v1/users', $user(['is_active' => false]))->assertCreated();

    expect(User::withoutGlobalScopes()->where('business_id', $b->id)->where('is_active', true)->count())->toBe(2);
});

it('refuses reactivating a user at the limit, and allows edits and deactivation', function () {
    $b = limBusiness(limPlan(users: 2));
    $admin = limAdmin($b);
    $active = User::factory()->seller()->create(['business_id' => $b->id]);
    $inactive = User::factory()->seller()->inactive()->create(['business_id' => $b->id]);
    Sanctum::actingAs($admin);

    $this->patchJson("/api/v1/users/{$inactive->id}", ['is_active' => true])
        ->assertStatus(422)->assertExactJson(limReached('users', 2, 2));
    expect($inactive->fresh()->is_active)->toBeFalse();

    // Already active: re-sending is_active true is an edit, not an add.
    $this->patchJson("/api/v1/users/{$active->id}", ['name' => 'Renamed', 'is_active' => true])->assertOk();
    $this->patchJson("/api/v1/users/{$inactive->id}", ['name' => 'Still off'])->assertOk();

    $this->patchJson("/api/v1/users/{$active->id}", ['is_active' => false])->assertOk();
    $this->patchJson("/api/v1/users/{$inactive->id}", ['is_active' => true])->assertOk();
    expect($inactive->fresh()->is_active)->toBeTrue();
});

it('a user add-on lifts the user limit', function () {
    $b = limBusiness(limPlan(users: 1));
    Sanctum::actingAs(limAdmin($b));
    $payload = fn () => ['name' => 'U', 'email' => 'lim-'.uniqid().'@test.com', 'password' => 'secret-pass', 'role' => 'seller'];

    $this->postJson('/api/v1/users', $payload())->assertStatus(422)->assertExactJson(limReached('users', 1, 1));
    limAddon($b, 'user', 2);
    $this->postJson('/api/v1/users', $payload())->assertCreated();
    $this->postJson('/api/v1/users', $payload())->assertCreated();
    $this->postJson('/api/v1/users', $payload())->assertStatus(422)->assertExactJson(limReached('users', 3, 3));
});

// ── Products ────────────────────────────────────────────────────────────────

it('refuses a product at the limit with the exact body', function () {
    $b = limBusiness(limPlan(products: 2));
    $cat = limCategory($b);
    Sanctum::actingAs(limAdmin($b));

    $this->postJson('/api/v1/products', limProduct($cat))->assertCreated();
    $this->postJson('/api/v1/products', limProduct($cat, 'Off') + ['is_active' => false])->assertCreated();
    $this->postJson('/api/v1/products', limProduct($cat))
        ->assertStatus(422)->assertExactJson(limReached('products', 2, 2));
});

it('does not limit products on a plan with no product maximum', function () {
    $b = limBusiness(limPlan(products: null));
    $cat = limCategory($b);
    Sanctum::actingAs(limAdmin($b));

    $this->postJson('/api/v1/products', limProduct($cat))->assertCreated();
    $this->postJson('/api/v1/products', limProduct($cat))->assertCreated();
});

// ── Existing over-limit records ─────────────────────────────────────────────

it('keeps existing over-limit records working', function () {
    $b = limBusiness(limPlan(shops: 1, users: 1, products: 1), shops: 3);
    $cat = limCategory($b);
    [$p1, $p2] = BusinessContext::run($b, fn () => [
        Product::create(limProduct($cat, 'Old A'))->id, Product::create(limProduct($cat, 'Old B'))->id,
    ]);
    $admin = limAdmin($b);
    $seller = User::factory()->seller()->create(['business_id' => $b->id]);
    Sanctum::actingAs($admin);

    $shops = collect($this->getJson('/api/v1/locations')->assertOk()->json('data'))->where('type', 'shop');
    expect($shops)->toHaveCount(3);
    $this->patchJson("/api/v1/locations/{$shops->first()['id']}", ['geofence_lat' => -6.8, 'geofence_lng' => 39.28])->assertOk();

    expect($this->getJson('/api/v1/products')->assertOk()->json('meta.total'))->toBe(2);
    $this->patchJson("/api/v1/products/{$p2}", ['name' => 'Old B renamed'])->assertOk();

    expect($this->getJson('/api/v1/users')->assertOk()->json('meta.total'))->toBe(2);
    $this->patchJson("/api/v1/users/{$seller->id}", ['name' => 'Seller renamed'])->assertOk();

    $this->postJson('/api/v1/locations', ['name' => 'More'])->assertStatus(422)->assertExactJson(limReached('shops', 1, 3));
    $this->postJson('/api/v1/products', limProduct($cat))->assertStatus(422)->assertExactJson(limReached('products', 1, 2));
});

// ── Super Admin ─────────────────────────────────────────────────────────────

it('lets the Super Admin add a shop over the limit, with a warning', function () {
    $b = limBusiness(limPlan(shops: 2), shops: 1, closed: 1);
    Sanctum::actingAs(User::factory()->superAdmin()->create());
    $url = "/api/v1/platform/businesses/{$b->id}/locations";

    $ok = $this->postJson($url, ['name' => 'Within', 'type' => 'shop'])->assertCreated();
    expect($ok->json())->not->toHaveKey('warning');

    $over = $this->postJson($url, ['name' => 'Beyond', 'type' => 'shop'])->assertCreated();
    expect($over->json('warning'))->toBe('Over plan limit: 3/2 shops')
        ->and($over->json('data.name'))->toBe('Beyond');

    // A store never counts.
    expect($this->postJson($url, ['name' => 'Depot', 'type' => 'store'])->assertCreated()->json())->not->toHaveKey('warning');

    // Reactivating a shop over the limit also warns; a rename does not.
    $closed = BusinessContext::run($b, fn () => Location::where('is_active', false)->value('id'));
    expect($this->patchJson("{$url}/{$closed}", ['name' => 'Renamed'])->assertOk()->json())->not->toHaveKey('warning');
    $re = $this->patchJson("{$url}/{$closed}", ['is_active' => true])->assertOk();
    expect($re->json('warning'))->toBe('Over plan limit: 4/2 shops')
        ->and($re->json('data.is_active'))->toBeTrue();

    expect(limShopCount($b))->toBe(4);
});

it('warns when the new-business wizard creates more shops than the plan allows', function () {
    Sanctum::actingAs(User::factory()->superAdmin()->create());
    $u = uniqid();
    $payload = fn (array $shops) => [
        'name' => "Lim Wizard {$u}".count($shops), 'industry' => 'retail', 'contact_phone' => '0754 000 111',
        'owner_name' => 'Jane', 'plan_id' => Plan::where('code', 'starter')->value('id'), 'start' => 'trial',
        'admin' => ['name' => 'A', 'email' => 'lim-'.uniqid().'@example.com', 'password' => 'secret-pass-1'],
        'business_type' => 'retail', 'store_name' => 'Main Store', 'shops' => $shops,
    ];

    $ok = $this->postJson('/api/v1/platform/businesses', $payload(['One']))->assertCreated();
    expect($ok->json())->not->toHaveKey('warning');

    $over = $this->postJson('/api/v1/platform/businesses', $payload(['One', 'Two', 'Three']))->assertCreated();
    expect($over->json('warning'))->toBe('Over plan limit: 3/1 shops')
        ->and($over->json('data.id'))->toBeInt();
});

// ── Concurrency (Review Focus 2) ────────────────────────────────────────────
// A true parallel request is not possible in one PHP process, so the race is pinned in
// two halves: (1) every limited create/reactivate takes the business row lock, and keeps
// it until its transaction ends; (2) while another connection holds that lock, a create
// waits on it (here: fails at lock_timeout) and inserts nothing. Together: two concurrent
// creates serialise on the row, and the second recounts after the first commits.
// Business 1 is used because the other connection only sees committed rows.

it('takes the business row lock on a limited write', function (string $path) {
    Sanctum::actingAs(User::factory()->admin()->create());
    $inactive = User::factory()->seller()->inactive()->create();
    $cat = BusinessContext::run(1, fn () => Category::create(['name' => 'Lim Lock Cat '.uniqid()])->id);

    expect(limRowLockedElsewhere(1))->toBeFalse();

    // The request runs inside the test's transaction, so a lock it took is still held.
    match ($path) {
        'shop create' => $this->postJson('/api/v1/locations', ['name' => 'Lim Lock Shop'])->assertCreated(),
        'user create' => $this->postJson('/api/v1/users', [
            'name' => 'Lock', 'email' => 'lim-'.uniqid().'@test.com', 'password' => 'secret-pass', 'role' => 'seller',
        ])->assertCreated(),
        'user reactivate' => $this->patchJson("/api/v1/users/{$inactive->id}", ['is_active' => true])->assertOk(),
        'product create' => $this->postJson('/api/v1/products', limProduct($cat))->assertCreated(),
    };

    expect(limRowLockedElsewhere(1))->toBeTrue();
})->with(['shop create', 'user create', 'user reactivate', 'product create']);

it('does not lock the business row for an edit that adds nothing', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $seller = User::factory()->seller()->create();

    $this->patchJson("/api/v1/users/{$seller->id}", ['name' => 'Lim Renamed', 'is_active' => true])->assertOk();

    expect(limRowLockedElsewhere(1))->toBeFalse();
});

it('a shop create waits for the business row lock held by another transaction', function () {
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);
    $before = limShopCount(Business::findOrFail(1));

    $other = DB::connection('pgsql_owner');
    $other->beginTransaction();
    try {
        $other->selectOne('SELECT id FROM businesses WHERE id = 1 FOR NO KEY UPDATE');

        DB::statement("SET LOCAL lock_timeout = '300ms'");
        $this->withoutExceptionHandling();
        expect(fn () => $this->postJson('/api/v1/locations', ['name' => 'Lim Racing Shop']))
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $other->rollBack();
    }

    expect(limShopCount(Business::findOrFail(1)))->toBe($before);
});
