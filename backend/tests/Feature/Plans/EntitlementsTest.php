<?php

use App\Models\Business;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Subscription\Entitlements;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

function entPlanId(string $code): int
{
    return Plan::where('code', $code)->value('id');
}

function entBusiness(string $planCode = 'business', array $over = []): Business
{
    return entPaid(Business::create($over + [
        'name' => 'Ent Biz', 'slug' => 'ent-biz-'.uniqid(), 'industry' => 'retail',
        'contact_phone' => '0754 000 555', 'owner_name' => 'O', 'is_active' => true,
        'plan_id' => entPlanId($planCode), 'trial_ends_at' => now()->addDays(20)->toDateString(),
    ])->refresh());
}

/** A paid period across every date these tests use, so they see the plan's own limits (trials are capped: TrialLimitsTest). */
function entPaid(Business $b): Business
{
    if ($b->plan_id !== null) {
        \App\Models\SubscriptionEntry::create([
            'business_id' => $b->id, 'type' => 'subscription', 'plan_id' => $b->plan_id, 'billing_cycle' => 'annual',
            'period_start' => '2026-01-01', 'period_end' => '2030-12-31', 'amount' => 1, 'payment_method' => 'cash', 'paid_at' => '2026-01-01',
        ]);
    }

    return $b;
}


function entAddon(Business $b, string $type, int $qty, string $start, string $end, array $over = []): SubscriptionEntry
{
    return SubscriptionEntry::create($over + [
        'business_id' => $b->id, 'type' => 'addon', 'addon_type' => $type, 'addon_quantity' => $qty,
        'period_start' => $start, 'period_end' => $end, 'amount' => 1000, 'payment_method' => 'cash',
    ]);
}

function entShops(Business $b, int $active, int $inactive = 0): void
{
    BusinessContext::run($b, function () use ($active, $inactive) {
        Location::create(['name' => 'Ent Store', 'type' => 'store', 'is_active' => true]);
        for ($i = 0; $i < $active; $i++) {
            Location::create(['name' => "Ent Shop {$i}", 'type' => 'shop', 'is_active' => true]);
        }
        for ($i = 0; $i < $inactive; $i++) {
            Location::create(['name' => "Ent Closed {$i}", 'type' => 'shop', 'is_active' => false]);
        }
    });
}

function entHeaders(User $user): array
{
    Auth::forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
}

function entDay(string $date): Carbon
{
    return Carbon::parse($date, 'Africa/Dar_es_Salaam')->startOfDay();
}

afterEach(fn () => Carbon::setTestNow());

it('takes features from the plan, in canonical order', function () {
    expect(Entitlements::for(entBusiness('starter'))->features())->toBe([]);

    $business = Entitlements::for(entBusiness('business'));
    expect($business->features())->toBe(['bank_cash', 'purchase_forecast', 'branch_transfers', 'attendance'])
        ->and($business->hasFeature('bank_cash'))->toBeTrue()
        ->and($business->hasFeature('consolidated_dashboard'))->toBeFalse();

    expect(Entitlements::for(Business::findOrFail(1))->features())->toEqualCanonicalizing(Plan::FEATURES);
});

it('treats a business with no plan as the cheapest active plan (Starter)', function () {
    $e = Entitlements::for(entBusiness('business', ['plan_id' => null]));

    expect($e->features())->toBe(Plan::where('code', 'starter')->value('features'))
        ->and($e->toArray()['plan'])->toBe(['code' => 'starter', 'name' => 'Starter'])
        ->and($e->limit('shops')['max'])->toBe(1)
        ->and($e->limit('users')['max'])->toBe(3)
        ->and($e->limit('products')['max'])->toBe(2000);

    // The cheapest *active* plan: with Starter off, Business is the fallback.
    Plan::where('code', 'starter')->update(['is_active' => false]);
    expect(Entitlements::for(entBusiness('business', ['plan_id' => null]))->toArray()['plan']['code'])->toBe('business');
});

it('takes modules from the business, dropping unknown keys', function () {
    $e = Entitlements::for(entBusiness('business', ['modules' => ['distribution', 'bogus', 'customers']]));

    expect($e->modules())->toBe(['customers', 'distribution'])
        ->and($e->hasModule('customers'))->toBeTrue()
        ->and($e->hasModule('attendance'))->toBeFalse()
        ->and($e->hasModule('bogus'))->toBeFalse();

    expect(Entitlements::for(Business::findOrFail(1))->modules())->toBe(array_values(array_diff(Business::MODULES, ['measured_products'])));
});

it('counts active shops, active users and all products', function () {
    $b = entBusiness('business');
    entShops($b, active: 2, inactive: 1);
    User::factory()->admin()->create(['business_id' => $b->id]);
    User::factory()->seller()->create(['business_id' => $b->id]);
    User::factory()->seller()->inactive()->create(['business_id' => $b->id]);

    $e = Entitlements::for($b);
    expect($e->limit('shops'))->toBe(['max' => 3, 'used' => 2])
        ->and($e->limit('users'))->toBe(['max' => 10, 'used' => 2])
        ->and($e->limit('products'))->toBe(['max' => 10000, 'used' => 0]);

    $hb = Entitlements::for(Business::findOrFail(1))->limit('products');
    expect($hb['used'])->toBe(BusinessContext::run(1, fn () => Product::count()));
});

it('raises the limit with an active add-on and drops it the day after period_end', function () {
    $b = entBusiness('business');
    entAddon($b, 'branch', 2, '2026-12-01', '2026-12-31');
    entAddon($b, 'user', 5, '2026-12-01', '2026-12-31');
    entAddon($b, 'sms', 100, '2026-12-01', '2026-12-31');

    expect(Entitlements::for($b, entDay('2026-11-30'))->limit('shops')['max'])->toBe(3)
        ->and(Entitlements::for($b, entDay('2026-12-01'))->limit('shops')['max'])->toBe(5)
        ->and(Entitlements::for($b, entDay('2026-12-31'))->limit('shops')['max'])->toBe(5)
        ->and(Entitlements::for($b, entDay('2026-12-31'))->limit('users')['max'])->toBe(15)
        ->and(Entitlements::for($b, entDay('2027-01-01'))->limit('shops')['max'])->toBe(3)
        ->and(Entitlements::for($b, entDay('2027-01-01'))->limit('users')['max'])->toBe(10);
});

it('uses the East Africa calendar date for add-on expiry by default', function () {
    $b = entBusiness('business');
    entAddon($b, 'branch', 2, '2026-12-01', '2026-12-31');

    // 23:30 EAT on the last day is 20:30 UTC: still active.
    Carbon::setTestNow(Carbon::parse('2026-12-31 20:30:00', 'UTC'));
    expect(Entitlements::for($b)->limit('shops')['max'])->toBe(5);

    // 00:30 EAT the next day is still 31 Dec in UTC: already expired.
    Carbon::setTestNow(Carbon::parse('2026-12-31 21:30:00', 'UTC'));
    expect(Entitlements::for($b)->limit('shops')['max'])->toBe(3);
});

it('ignores voided add-ons', function () {
    $b = entBusiness('business');
    entAddon($b, 'branch', 4, '2026-12-01', '2026-12-31', ['voided_at' => now()]);

    expect(Entitlements::for($b, entDay('2026-12-15'))->limit('shops')['max'])->toBe(3);
});

it('treats a NULL plan maximum as unlimited', function () {
    Plan::where('code', 'business')->update(['max_products' => null]);
    $b = entBusiness('business');

    $e = Entitlements::for($b);
    expect($e->limit('products'))->toBe(['max' => null, 'used' => 0])
        ->and($e->canAdd('products', 1000000))->toBeTrue();
});

it('checks and asserts room under a limit', function () {
    $b = entBusiness('starter');
    entShops($b, active: 1);

    $e = Entitlements::for($b);
    expect($e->canAdd('shops'))->toBeFalse()
        ->and($e->canAdd('users'))->toBeTrue()
        ->and($e->canAdd('users', 4))->toBeFalse();

    try {
        $e->assertCanAdd('shops');
        $this->fail('Expected a plan_limit_reached response.');
    } catch (HttpResponseException $ex) {
        expect($ex->getResponse()->getStatusCode())->toBe(422)
            ->and($ex->getResponse()->getData(true))->toBe([
                'code' => 'plan_limit_reached', 'limit' => 'shops', 'max' => 1, 'used' => 1,
                'message' => 'Your plan allows 1 shops. Contact Biashara Kidigit to add more.',
            ]);
    }

    $e->assertCanAdd('users', 3);
    expect(true)->toBeTrue();
});

it('recounts usage when asserting, so a create earlier in the request is seen', function () {
    $b = entBusiness('starter');
    $e = Entitlements::for($b);
    expect($e->limit('shops')['used'])->toBe(0);

    entShops($b, active: 1);

    expect(fn () => $e->assertCanAdd('shops'))->toThrow(HttpResponseException::class);
});

it('names the cheapest active plan for a feature', function () {
    $e = Entitlements::for(entBusiness('starter'));

    expect($e->requiredPlanFor('bank_cash'))->toBe('Business')
        ->and($e->requiredPlanFor('consolidated_dashboard'))->toBe('Professional')
        ->and($e->requiredPlanFor('nope'))->toBeNull();

    Plan::where('code', 'business')->update(['is_active' => false]);
    expect(Entitlements::for(entBusiness('starter'))->requiredPlanFor('bank_cash'))->toBe('Professional');
});

it('defaults direct purchase roles and keeps only known roles', function () {
    expect(Entitlements::for(entBusiness())->directPurchaseRoles())->toBe(['admin', 'store_keeper']);

    $b = entBusiness('business', ['settings' => ['direct_purchase_roles' => ['seller', 'super_admin', 'admin']]]);
    expect(Entitlements::for($b)->directPurchaseRoles())->toBe(['admin', 'seller']);

    $none = entBusiness('business', ['settings' => ['direct_purchase_roles' => []]]);
    expect(Entitlements::for($none)->directPurchaseRoles())->toBe([]);
});

function entRoutedRequest(): Request
{
    $request = Request::create('/x');
    $request->setRouteResolver(fn () => new Route('GET', 'x', []));
    app()->instance('request', $request);

    return $request;
}

it('does not memoise outside an HTTP request', function () {
    app()->instance('request', Request::create('/x')); // no route: console / job
    $b = entBusiness();

    expect(Entitlements::for($b))->not->toBe(Entitlements::for($b))
        ->and(request()->attributes->has('business_entitlements'))->toBeFalse();
});

it('forgets the memo for that business, or for any business', function () {
    $request = entRoutedRequest();
    $b = entBusiness();
    $first = Entitlements::for($b);

    Entitlements::forget(entBusiness());
    expect(Entitlements::for($b))->toBe($first);

    Entitlements::forget($b);
    expect($request->attributes->has('business_entitlements'))->toBeFalse();
    $second = Entitlements::for($b);
    expect($second)->not->toBe($first);

    Entitlements::forget();
    expect(Entitlements::for($b))->not->toBe($second);
});

it("restores a seller's context after counting", function () {
    $b = entBusiness('business');
    entShops($b, active: 3);
    $shop = BusinessContext::run($b, fn () => Location::where('type', 'shop')->value('id'));

    BusinessContext::set($b->id);
    DB::statement("SELECT set_config('app.role', 'seller', false)");
    DB::statement('SELECT set_config(?, ?, false)', ['app.location_ids', json_encode([$shop])]);

    try {
        expect(Entitlements::for($b)->limit('shops')['used'])->toBe(3);

        $after = DB::selectOne("SELECT current_setting('app.role', true) AS role, current_setting('app.location_ids', true) AS loc");
        expect($after->role)->toBe('seller')
            ->and($after->loc)->toBe(json_encode([$shop]))
            ->and(BusinessContext::id())->toBe($b->id)
            ->and(Location::pluck('id')->all())->toBe([$shop]);
    } finally {
        DB::unprepared('RESET app.role');
        DB::unprepared('RESET app.location_ids');
        BusinessContext::set(null);
    }
});

it('memoises per request and business', function () {
    $request = entRoutedRequest();
    $b = entBusiness();

    $first = Entitlements::for($b);
    expect(Entitlements::for($b))->toBe($first)
        ->and($request->attributes->get('business_entitlements'))->toBe($first)
        ->and(Entitlements::for(entBusiness()))->not->toBe($first)
        ->and(Entitlements::for($b, entDay('2026-12-15')))->not->toBe($first);
});

it('exposes entitlements on /me with the agreed shape', function () {
    $res = $this->getJson('/api/v1/auth/me', entHeaders(User::factory()->admin()->create()))->assertOk();

    $ent = $res->json('data.business.entitlements');
    expect(array_keys($ent))->toBe(['plan', 'features', 'modules', 'limits', 'direct_purchase_roles', 'locked', 'trial_capped_to'])
        ->and($ent['plan'])->toBe(['code' => 'professional', 'name' => 'Professional'])
        ->and($ent['features'])->toEqualCanonicalizing(Plan::FEATURES)
        ->and($ent['modules'])->toBe(array_values(array_diff(Business::MODULES, ['measured_products'])))
        ->and(array_keys($ent['limits']))->toBe(['shops', 'users', 'products'])
        ->and(array_keys($ent['limits']['shops']))->toBe(['max', 'used'])
        ->and($ent['direct_purchase_roles'])->toBe(['admin', 'store_keeper'])
        ->and($ent['locked'])->toBe([]);
});

it('reports locked features with their required plan and counts shops the same for a seller', function () {
    $b = entBusiness('starter');
    entShops($b, active: 1, inactive: 1);
    $shop = BusinessContext::run($b, fn () => Location::where('type', 'shop')->where('is_active', true)->value('id'));
    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);

    $ent = $this->getJson('/api/v1/auth/me', entHeaders($seller))->assertOk()->json('data.business.entitlements');

    expect($ent['locked']['bank_cash'])->toBe('Business')
        ->and($ent['locked']['consolidated_dashboard'])->toBe('Professional')
        ->and(array_keys($ent['locked']))->toBe(Plan::FEATURES)
        ->and($ent['limits']['shops'])->toBe(['max' => 1, 'used' => 1])
        ->and($ent['limits']['users'])->toBe(['max' => 3, 'used' => 1]);
});

it('includes entitlements in the login payload', function () {
    $user = User::factory()->admin()->create(['email' => 'ent-login-'.uniqid().'@example.com']);

    $this->postJson('/api/v1/auth/login', ['login' => $user->email, 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.user.business.entitlements.plan.code', 'professional');
});

it('shows modules and limits on the platform business detail', function () {
    $b = entBusiness('business', ['modules' => ['customers']]);
    entShops($b, active: 2);

    $this->getJson('/api/v1/platform/businesses/'.$b->id, entHeaders(User::factory()->superAdmin()->create()))
        ->assertOk()
        ->assertJsonPath('data.modules', ['customers'])
        ->assertJsonPath('data.limits.shops', ['max' => 3, 'used' => 2])
        ->assertJsonPath('data.limits.users', ['max' => 10, 'used' => 0])
        ->assertJsonPath('data.limits.products', ['max' => 10000, 'used' => 0]);
});

it('lets the super admin set modules, which the business sees on its next request', function () {
    $b = entBusiness('business');
    $admin = User::factory()->admin()->create(['business_id' => $b->id]);
    $super = User::factory()->superAdmin()->create();

    $this->getJson('/api/v1/auth/me', entHeaders($admin))->assertJsonPath('data.business.entitlements.modules', []);

    $this->patchJson("/api/v1/platform/businesses/{$b->id}/modules", ['modules' => ['wholesale_tier', 'customers']], entHeaders($super))
        ->assertOk()
        ->assertJsonPath('data.modules', ['customers', 'wholesale_tier']);

    expect($b->fresh()->modules)->toBe(['customers', 'wholesale_tier']);
    $this->getJson('/api/v1/auth/me', entHeaders($admin))->assertJsonPath('data.business.entitlements.modules', ['customers', 'wholesale_tier']);

    $this->patchJson("/api/v1/platform/businesses/{$b->id}/modules", ['modules' => []], entHeaders($super))
        ->assertOk()->assertJsonPath('data.modules', []);
    expect($b->fresh()->modules)->toBe([]);
});

it('validates the modules payload', function () {
    $b = entBusiness('business', ['modules' => ['customers']]);
    $headers = entHeaders(User::factory()->superAdmin()->create());
    $url = "/api/v1/platform/businesses/{$b->id}/modules";

    $this->patchJson($url, [], $headers)->assertUnprocessable()->assertJsonValidationErrors('modules');
    $this->patchJson($url, ['modules' => 'customers'], $headers)->assertUnprocessable()->assertJsonValidationErrors('modules');
    $this->patchJson($url, ['modules' => ['bogus']], $headers)->assertUnprocessable()->assertJsonValidationErrors('modules.0');
    $this->patchJson($url, ['modules' => ['customers', 'customers']], $headers)->assertUnprocessable()->assertJsonValidationErrors('modules.0');

    expect($b->fresh()->modules)->toBe(['customers']);
});

it('refuses the modules endpoint to business users', function () {
    $b = entBusiness('business');

    $this->patchJson("/api/v1/platform/businesses/{$b->id}/modules", ['modules' => ['customers']], entHeaders(User::factory()->admin()->create()))
        ->assertForbidden();

    expect($b->fresh()->modules)->toBe([]);
});
