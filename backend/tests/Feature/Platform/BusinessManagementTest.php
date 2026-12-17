<?php

use App\Models\Business;
use App\Models\Location;
use App\Models\Plan;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Services\Platform\CreateBusiness;
use App\Support\BusinessContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Bearer headers for a fresh token of $user; guards are reset so each request authenticates on its own token. */
function bmHeaders(User $user): array
{
    Auth::forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
}

function bmSuperAdmin(): array
{
    return bmHeaders(User::factory()->superAdmin()->create());
}

function bmPayload(array $overrides = []): array
{
    $u = uniqid();

    return array_replace_recursive([
        'name' => "Wizard Biz {$u}",
        'industry' => 'retail',
        'contact_phone' => '0754 000 111',
        'owner_name' => 'Jane Owner',
        'contact_email' => "owner-{$u}@example.com",
        'address' => 'Dar es Salaam',
        'tin' => '123-456-789',
        'plan_id' => Plan::where('code', 'business')->value('id'),
        'start' => 'trial',
        'admin' => [
            'name' => 'First Admin',
            'email' => "Admin-{$u}@Example.com",
            'password' => 'secret-pass-1',
        ],
        'business_type' => 'retail', 'store_name' => 'Main Store',
        'shops' => ['Kariakoo Shop', 'Mlimani Shop'],
    ], $overrides);
}

function bmCreate(array $overrides = []): Business
{
    $headers = bmSuperAdmin();
    $id = test()->postJson('/api/v1/platform/businesses', bmPayload($overrides), $headers)
        ->assertCreated()
        ->json('data.id');

    return Business::findOrFail($id);
}

function bmLogin(string $login, string $password = 'secret-pass-1'): array
{
    Auth::forgetGuards();
    $token = test()->postJson('/api/v1/auth/login', ['login' => $login, 'password' => $password])
        ->assertOk()
        ->json('data.token');
    // Like a fresh production request: no guard state and no business context left over
    // (the test's default business-1 context would scope this admin's token lookup away).
    Auth::forgetGuards();
    BusinessContext::set(null);

    return ['Authorization' => 'Bearer '.$token];
}

it('wizard creates a business with its store, shops and first admin', function () {
    $payload = bmPayload(['admin' => ['phone' => '0754 999 321']]);
    $res = $this->postJson('/api/v1/platform/businesses', $payload, bmSuperAdmin())->assertCreated();
    expect(array_keys($res->json('data')))->toBe(['id']);

    $b = Business::findOrFail($res->json('data.id'));
    expect($b->name)->toBe($payload['name'])
        ->and($b->slug)->toStartWith('wizard-biz-')
        ->and($b->owner_name)->toBe('Jane Owner')
        ->and($b->plan_id)->toBe($payload['plan_id'])
        ->and($b->is_active)->toBeTrue()
        ->and($b->trial_ends_at->toDateString())->toBe(now('Africa/Dar_es_Salaam')->addDays(29)->toDateString())
        ->and(SubscriptionEntry::where('business_id', $b->id)->count())->toBe(0);

    $locations = BusinessContext::run($b, fn () => Location::orderBy('id')->get(['name', 'type'])->toArray());
    expect($locations)->toBe([
        ['name' => 'Main Store', 'type' => 'store'],
        ['name' => 'Kariakoo Shop', 'type' => 'shop'],
        ['name' => 'Mlimani Shop', 'type' => 'shop'],
    ]);

    $admin = User::withoutGlobalScopes()->where('business_id', $b->id)->sole();
    expect($admin->role)->toBe('admin')
        ->and($admin->email)->toBe(mb_strtolower($payload['admin']['email']))
        ->and($admin->phone)->toBe('255754999321')
        ->and($admin->location_id)->toBeNull();

    // The admin logs in (by email, any case) and sees only its own business's locations.
    $headers = bmLogin($payload['admin']['email']);
    $names = collect($this->getJson('/api/v1/locations', $headers)->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
    expect($names)->toBe(['Kariakoo Shop', 'Main Store', 'Mlimani Shop']);
    // The new business is on trial, so its admin can write.
    $this->postJson('/api/v1/categories', ['name' => 'Wizard Cat'], $headers)->assertCreated();
});

it('wizard admin phone is optional', function () {
    $b = bmCreate();
    expect(User::withoutGlobalScopes()->where('business_id', $b->id)->sole()->phone)->toBeNull();
});

it('wizard with a first payment records a subscription entry and starts active', function () {
    $sa = User::factory()->superAdmin()->create();
    $payload = bmPayload([
        'start' => 'payment',
        'payment' => ['billing_cycle' => 'annual', 'period_start' => '2026-12-01', 'amount' => 460000,
            'payment_method' => 'mpesa', 'payment_reference' => 'MP123', 'paid_at' => '2026-11-27'],
    ]);
    $id = $this->postJson('/api/v1/platform/businesses', $payload, bmHeaders($sa))->assertCreated()->json('data.id');

    $b = Business::findOrFail($id);
    $entry = SubscriptionEntry::where('business_id', $id)->sole();
    expect($b->trial_ends_at)->toBeNull()
        ->and($entry->type)->toBe('subscription')
        ->and($entry->plan_id)->toBe($payload['plan_id'])
        ->and($entry->billing_cycle)->toBe('annual')
        ->and($entry->period_start->toDateString())->toBe('2026-12-01')
        ->and($entry->period_end->toDateString())->toBe('2027-11-30')
        ->and((float) $entry->amount)->toBe(460000.0)
        ->and($entry->payment_method)->toBe('mpesa')
        ->and($entry->payment_reference)->toBe('MP123')
        ->and($entry->paid_at->toDateString())->toBe('2026-11-27')
        ->and($entry->created_by)->toBe($sa->id);
});

it('wizard monthly payment defaults period_start to today', function () {
    $b = bmCreate(['start' => 'payment', 'payment' => ['billing_cycle' => 'monthly', 'amount' => 40000,
        'payment_method' => 'cash', 'paid_at' => now('Africa/Dar_es_Salaam')->toDateString()]]);

    $entry = SubscriptionEntry::where('business_id', $b->id)->sole();
    $today = now('Africa/Dar_es_Salaam')->startOfDay();
    expect($entry->period_start->toDateString())->toBe($today->toDateString())
        ->and($entry->period_end->toDateString())->toBe($today->copy()->addMonthNoOverflow()->subDay()->toDateString());
});

it('wizard makes slugs unique', function () {
    $a = bmCreate(['name' => 'Same Name Shop']);
    $b = bmCreate(['name' => 'Same Name Shop']);
    expect($a->slug)->not->toBe($b->slug)->and($b->slug)->toStartWith('same-name-shop');
});

it('wizard validates required fields', function () {
    $headers = bmSuperAdmin();
    $before = Business::count();

    $p = bmPayload();
    unset($p['owner_name']);
    $this->postJson('/api/v1/platform/businesses', $p, $headers)->assertUnprocessable()->assertJsonValidationErrors(['owner_name']);

    $p = bmPayload();
    unset($p['admin']['email']);
    $this->postJson('/api/v1/platform/businesses', $p, $headers)->assertUnprocessable()->assertJsonValidationErrors(['admin.email']);

    $p = bmPayload();
    $p['shops'] = [];
    $this->postJson('/api/v1/platform/businesses', $p, $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['shops']);
    $this->postJson('/api/v1/platform/businesses', bmPayload(['start' => 'payment']), $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['payment.billing_cycle', 'payment.amount', 'payment.payment_method', 'payment.paid_at']);
    $this->postJson('/api/v1/platform/businesses', bmPayload(['start' => 'payment', 'payment' => ['billing_cycle' => 'monthly',
        'amount' => 1, 'payment_method' => 'paypal', 'paid_at' => '2026-11-27']]), $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['payment.payment_method']);

    expect(Business::count())->toBe($before);
});

it('wizard rejects an admin email or phone already used in another business and creates nothing', function () {
    $existing = User::factory()->admin()->create(['email' => 'taken-'.uniqid().'@example.com', 'phone' => '0754 111 222']);
    $headers = bmSuperAdmin();
    $before = Business::count();

    $this->postJson('/api/v1/platform/businesses', bmPayload(['admin' => ['email' => '  '.mb_strtoupper($existing->email)]]), $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['admin.email']);
    $this->postJson('/api/v1/platform/businesses', bmPayload(['admin' => ['phone' => '+255754111222']]), $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['admin.phone']);

    expect(Business::count())->toBe($before);
});

it('a failure after the business insert leaves nothing behind', function () {
    $createdId = null;
    Business::created(function (Business $b) use (&$createdId) {
        $createdId = $b->id;
    });
    $data = bmPayload(['shops' => ['Fine Shop', str_repeat('x', 101)]]);
    $data['admin']['email'] = mb_strtolower($data['admin']['email']);
    $before = Business::count();

    expect(fn () => app(CreateBusiness::class)->handle($data, null))->toThrow(QueryException::class);

    expect($createdId)->not->toBeNull()
        ->and(Business::count())->toBe($before)
        ->and(Business::whereKey($createdId)->exists())->toBeFalse()
        ->and(User::withoutGlobalScopes()->where('email', $data['admin']['email'])->exists())->toBeFalse()
        ->and(BusinessContext::run($createdId, fn () => Location::count()))->toBe(0)
        // The test's own context (business 1) is restored, PHP and DB side.
        ->and(BusinessContext::id())->toBe(1)
        ->and(DB::selectOne("select current_setting('app.business_id', true) as v")->v)->toBe('1');
});

it('index shows plan and access status and filters by status and expiry', function () {
    $b = bmCreate();
    $headers = bmSuperAdmin();

    $rows = collect($this->getJson('/api/v1/platform/businesses', $headers)->assertOk()->json('data'));
    $row = $rows->firstWhere('id', $b->id);
    expect(array_keys($row))->toEqualCanonicalizing(['id', 'name', 'slug', 'business_type', 'industry', 'owner_name', 'phone', 'plan', 'is_active', 'users_count', 'access', 'logo_url', 'wholesale'])
        ->and($row['phone'])->toBe('255754000111')  // stored normalised
        ->and($row['plan'])->toBe(['id' => $b->plan_id, 'code' => 'business', 'name' => 'Business'])
        ->and($row['users_count'])->toBe(1)
        ->and($row['access']['status'])->toBe('trial')
        ->and($row['access']['days_left'])->toBe(29);
    expect($rows->firstWhere('id', 1)['access']['status'])->toBe('active');

    $trial = collect($this->getJson('/api/v1/platform/businesses?status=trial', $headers)->assertOk()->json('data'));
    expect($trial->pluck('id'))->toContain($b->id)->not->toContain(1)
        ->and($trial->pluck('access.status')->unique()->all())->toBe(['trial']);

    // Businesses in grace are the most urgent to chase, so the expiry filter includes them; read-only ones are past it.
    $grace = bmCreate();
    $grace->update(['trial_ends_at' => now('Africa/Dar_es_Salaam')->subDays(3)->toDateString()]);
    $readOnly = bmCreate();
    $readOnly->update(['trial_ends_at' => now('Africa/Dar_es_Salaam')->subDays(8)->toDateString()]);

    $expiring = collect($this->getJson('/api/v1/platform/businesses?expiring_within=30', $headers)->assertOk()->json('data'));
    expect($expiring->pluck('id'))->toContain($b->id, $grace->id)->not->toContain(1, $readOnly->id)
        ->and($expiring->firstWhere('id', $grace->id)['access']['status'])->toBe('grace');

    $this->getJson('/api/v1/platform/businesses?status=bogus', $headers)->assertUnprocessable();
});

it('index loads subscription entries without N+1', function () {
    bmCreate();
    bmCreate();
    $headers = bmSuperAdmin();

    DB::enableQueryLog();
    $this->getJson('/api/v1/platform/businesses', $headers)->assertOk();
    $entryQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'subscription_entries'));
    DB::disableQueryLog();

    expect($entryQueries)->toHaveCount(1);
});

it('show returns details, users, locations and all entries newest first', function () {
    $b = bmCreate(['start' => 'payment', 'payment' => ['billing_cycle' => 'monthly', 'amount' => 40000,
        'payment_method' => 'cash', 'paid_at' => '2026-11-27']]);
    $older = SubscriptionEntry::where('business_id', $b->id)->sole();
    $voided = SubscriptionEntry::create(['business_id' => $b->id, 'type' => 'extension', 'period_start' => '2027-01-01',
        'period_end' => '2027-01-05', 'note' => 'goodwill', 'voided_at' => now(), 'void_reason' => 'mistake']);
    $headers = bmSuperAdmin();

    $data = $this->getJson("/api/v1/platform/businesses/{$b->id}", $headers)->assertOk()->json('data');

    expect($data['id'])->toBe($b->id)
        ->and($data['email'])->toBe($b->contact_email)
        ->and($data['address'])->toBe('Dar es Salaam')
        ->and($data['tin'])->toBe('123-456-789')
        ->and($data['trial_ends_at'])->toBeNull()
        ->and($data['access']['status'])->toBe('active')
        ->and($data['plan']['code'])->toBe('business');
    expect($data['users'])->toHaveCount(1)
        ->and(array_keys($data['users'][0]))->toEqualCanonicalizing(['id', 'name', 'email', 'phone', 'role', 'is_active', 'can_impersonate']);
    expect(collect($data['locations'])->pluck('name')->all())->toEqualCanonicalizing(['Main Store', 'Kariakoo Shop', 'Mlimani Shop'])
        ->and(array_keys($data['locations'][0]))->toEqualCanonicalizing(['id', 'name', 'type', 'is_active']);
    expect(collect($data['entries'])->pluck('id')->all())->toBe([$voided->id, $older->id])
        ->and($data['entries'][0]['void_reason'])->toBe('mistake')
        ->and($data['entries'][1]['period_start'])->toBe(now('Africa/Dar_es_Salaam')->toDateString());

    $this->getJson('/api/v1/platform/businesses/999999', $headers)->assertNotFound();
});

it('update edits details but not the plan or slug', function () {
    $b = bmCreate();
    $otherPlan = Plan::where('code', 'starter')->value('id');

    $this->putJson("/api/v1/platform/businesses/{$b->id}", [
        'name' => 'Renamed Biz', 'owner_name' => 'New Owner', 'contact_phone' => '0700 000 000',
        'contact_email' => 'new@example.com', 'address' => 'Arusha', 'tin' => '999', 'industry' => 'beauty',
        'plan_id' => $otherPlan, 'slug' => 'hacked', 'is_active' => false,
    ], bmSuperAdmin())->assertOk()->assertJsonPath('data.name', 'Renamed Biz');

    $fresh = $b->fresh();
    expect($fresh->name)->toBe('Renamed Biz')
        ->and($fresh->owner_name)->toBe('New Owner')
        ->and($fresh->contact_phone)->toBe('255700000000')
        ->and($fresh->address)->toBe('Arusha')
        ->and($fresh->industry)->toBe('beauty')
        ->and($fresh->plan_id)->toBe($b->plan_id)
        ->and($fresh->slug)->toBe($b->slug)
        ->and($fresh->is_active)->toBeTrue();

    $this->putJson("/api/v1/platform/businesses/{$b->id}", ['owner_name' => ''], bmSuperAdmin())
        ->assertUnprocessable()->assertJsonValidationErrors(['owner_name']);
});

it('deactivating a business blocks its existing admin token', function () {
    $payload = bmPayload();
    $id = $this->postJson('/api/v1/platform/businesses', $payload, bmSuperAdmin())->assertCreated()->json('data.id');
    $adminHeaders = bmLogin($payload['admin']['email']);
    $this->getJson('/api/v1/products', $adminHeaders)->assertOk();

    $this->patchJson("/api/v1/platform/businesses/{$id}/active", ['is_active' => false], bmSuperAdmin())
        ->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.access.status', 'inactive');

    Auth::forgetGuards();
    $this->getJson('/api/v1/products', $adminHeaders)
        ->assertForbidden()
        ->assertExactJson(['code' => 'business_inactive', 'message' => 'This business account is not active.']);

    // The refused token was revoked: after switching the business back on, the admin signs in again.
    $this->patchJson("/api/v1/platform/businesses/{$id}/active", ['is_active' => true], bmSuperAdmin())->assertOk();
    Auth::forgetGuards();
    $this->getJson('/api/v1/products', $adminHeaders)->assertUnauthorized();
    Auth::forgetGuards();
    $this->getJson('/api/v1/products', bmLogin($payload['admin']['email']))->assertOk();

    $this->patchJson("/api/v1/platform/businesses/{$id}/active", [], bmSuperAdmin())
        ->assertUnprocessable()->assertJsonValidationErrors(['is_active']);
});

it('adds and updates locations scoped to the business', function () {
    $b = bmCreate();
    $headers = bmSuperAdmin();

    $shop = $this->postJson("/api/v1/platform/businesses/{$b->id}/locations", ['name' => 'Third Shop', 'type' => 'shop'], $headers)
        ->assertCreated()->assertJsonPath('data.name', 'Third Shop')->assertJsonPath('data.type', 'shop')->assertJsonPath('data.is_active', true)
        ->json('data');
    $this->postJson("/api/v1/platform/businesses/{$b->id}/locations", ['name' => 'Second Store', 'type' => 'store'], $headers)
        ->assertCreated();
    $this->postJson("/api/v1/platform/businesses/{$b->id}/locations", ['name' => 'X', 'type' => 'office'], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['type']);

    expect(BusinessContext::run($b, fn () => Location::whereKey($shop['id'])->exists()))->toBeTrue()
        ->and(Location::whereKey($shop['id'])->exists())->toBeFalse(); // not in business 1

    $this->patchJson("/api/v1/platform/businesses/{$b->id}/locations/{$shop['id']}", ['name' => 'Renamed Shop', 'is_active' => false], $headers)
        ->assertOk()->assertJsonPath('data.name', 'Renamed Shop')->assertJsonPath('data.is_active', false);
    $row = BusinessContext::run($b, fn () => Location::findOrFail($shop['id']));
    expect($row->name)->toBe('Renamed Shop')->and($row->is_active)->toBeFalse()->and($row->type)->toBe('shop');

    // Business 1's location through another business's URL: 404, untouched.
    $foreign = Location::orderBy('id')->firstOrFail();
    $this->patchJson("/api/v1/platform/businesses/{$b->id}/locations/{$foreign->id}", ['name' => 'Hijacked'], $headers)->assertNotFound();
    expect($foreign->fresh()->name)->not->toBe('Hijacked');
    $this->patchJson("/api/v1/platform/businesses/{$b->id}/locations/999999", ['name' => 'Nope'], $headers)->assertNotFound();
});

it('non-super-admins get 403 on every platform business route', function () {
    $b = Business::findOrFail(1);
    $locationId = Location::orderBy('id')->value('id');
    $headers = bmHeaders(User::factory()->admin()->create());

    $this->getJson('/api/v1/platform/businesses', $headers)->assertForbidden();
    $this->getJson("/api/v1/platform/businesses/{$b->id}", $headers)->assertForbidden();
    $this->postJson('/api/v1/platform/businesses', bmPayload(), $headers)->assertForbidden();
    $this->putJson("/api/v1/platform/businesses/{$b->id}", ['name' => 'x'], $headers)->assertForbidden();
    $this->patchJson("/api/v1/platform/businesses/{$b->id}/active", ['is_active' => false], $headers)->assertForbidden();
    $this->postJson("/api/v1/platform/businesses/{$b->id}/locations", ['name' => 'x', 'type' => 'shop'], $headers)->assertForbidden();
    $this->patchJson("/api/v1/platform/businesses/{$b->id}/locations/{$locationId}", ['name' => 'x'], $headers)->assertForbidden();

    expect($b->fresh()->is_active)->toBeTrue();
});

it('never switches off a business\'s only active store', function () {
    $b = bmCreate();
    $headers = bmSuperAdmin();
    $store = BusinessContext::run($b, fn () => Location::where('type', 'store')->where('is_active', true)->firstOrFail());

    $this->patchJson("/api/v1/platform/businesses/{$b->id}/locations/{$store->id}", ['is_active' => false], $headers)
        ->assertUnprocessable()->assertJsonPath('errors.is_active.0', "This is the business's only active store. Add or switch on another store first.");
    $this->patchJson("/api/v1/platform/businesses/{$b->id}/locations/{$store->id}", ['name' => 'Main Store'], $headers)->assertOk();

    $this->postJson("/api/v1/platform/businesses/{$b->id}/locations", ['name' => 'Second Store', 'type' => 'store'], $headers)->assertCreated();
    $this->patchJson("/api/v1/platform/businesses/{$b->id}/locations/{$store->id}", ['is_active' => false], $headers)
        ->assertOk()->assertJsonPath('data.is_active', false);
});

it('wizard creates a Wholesale & Retail business: retail with the wholesale tier on', function () {
    $b = bmCreate(['wholesale' => true]);
    expect($b->business_type)->toBe('retail')
        ->and($b->modules)->toBe(['wholesale_tier']);

    $headers = bmSuperAdmin();
    $this->getJson("/api/v1/platform/businesses/{$b->id}", $headers)->assertOk()
        ->assertJsonPath('data.wholesale', true);
    $row = collect($this->getJson('/api/v1/platform/businesses?type=retail', $headers)->json('data'))->firstWhere('id', $b->id);
    expect($row['wholesale'] ?? null)->toBeTrue();
});

it('wizard keeps a plain retail business at retail prices only', function () {
    $b = bmCreate(['wholesale' => false]);
    expect($b->modules ?? [])->toBe([]);
    $this->getJson("/api/v1/platform/businesses/{$b->id}", bmSuperAdmin())->assertJsonPath('data.wholesale', false);

    expect(bmCreate()->modules ?? [])->toBe([]);
    test()->postJson('/api/v1/platform/businesses', bmPayload(['wholesale' => 'yes']), bmSuperAdmin())
        ->assertUnprocessable()->assertJsonValidationErrors('wholesale');
});

// --- Changing the plan directly (owner request, 17 Dec 2026) -----------------

it('lets the super admin change the plan to an active plan of the same type', function () {
    $b = bmCreate();
    $h = bmSuperAdmin();
    $professional = Plan::where('code', 'professional')->firstOrFail();

    $this->patchJson("/api/v1/platform/businesses/{$b->id}/plan", ['plan_id' => $professional->id], $h)->assertOk()
        ->assertJsonPath('data.plan.code', 'professional');
    expect($b->fresh()->plan_id)->toBe($professional->id);

    // Access dates do not move with the plan.
    $this->getJson("/api/v1/platform/businesses/{$b->id}", $h)->assertJsonPath('data.access.ends_at', \App\Support\Subscription\AccessStatus::for($b->fresh())->toArray()['ends_at']);
});

it('refuses a plan of the other business type, an inactive plan, or an unknown one', function () {
    $b = bmCreate();
    $h = bmSuperAdmin();
    $vehiclePlan = Plan::where('business_type', 'vehicle')->where('is_active', true)->value('id');
    $inactive = Plan::create(['code' => 'old-'.uniqid(), 'name' => 'Old', 'business_type' => 'retail', 'monthly_price' => 1, 'annual_price' => 1, 'max_shops' => 1, 'max_users' => 1, 'max_products' => 1, 'sms_per_month' => 0, 'features' => [], 'is_active' => false]);

    foreach ([$vehiclePlan, $inactive->id, 999999] as $planId) {
        $this->patchJson("/api/v1/platform/businesses/{$b->id}/plan", ['plan_id' => $planId], $h)
            ->assertUnprocessable()->assertJsonValidationErrors('plan_id');
    }
    expect($b->fresh()->plan_id)->toBe(Plan::where('code', 'business')->value('id'));
});

it('lets only the super admin change a plan', function () {
    $b = bmCreate();
    $admin = User::withoutGlobalScopes()->where('business_id', $b->id)->firstOrFail();
    $this->patchJson("/api/v1/platform/businesses/{$b->id}/plan", ['plan_id' => Plan::where('code', 'starter')->value('id')], bmHeaders($admin))
        ->assertForbidden();
});
