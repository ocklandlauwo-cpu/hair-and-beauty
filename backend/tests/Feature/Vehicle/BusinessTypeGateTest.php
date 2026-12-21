<?php

use App\Models\Business;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Role;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Models\VehicleType;
use App\Support\BusinessContext;
use App\Support\BusinessDefaults;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

/*
 * Vehicle V1, Task 4: the business-type route gate, Fleet permissions filtered by business type,
 * and the users/roles rules of a vehicle business.
 */

const BTG_MISMATCH = ['code' => 'business_type_mismatch', 'message' => "This feature isn't available for this type of business."];

const BTG_VEHICLE_KEYS = ['users.manage', 'roles.manage', 'settings.manage', 'fleet.view', 'fleet.manage', 'drivers.manage', 'assignments.manage', 'fleet.expenses', 'fleet.incidents', 'rent.view', 'rent.manage', 'payments.record', 'payments.approve', 'payments.void', 'suspensions.approve', 'rent.reconcile', 'contracts.approve'];

function btgBusiness(string $type): Business
{
    $b = Business::create([
        'name' => 'BTG '.$type, 'slug' => 'btg-'.$type.'-'.uniqid(), 'owner_name' => 'O', 'industry' => $type,
        'business_type' => $type, 'is_active' => true,
        'plan_id' => Plan::where('code', $type === 'vehicle' ? 'veh_starter' : 'professional')->value('id'),
        'modules' => Business::MODULES,
        'trial_ends_at' => now()->addDays(20)->toDateString(),
    ])->refresh();
    // Paid: these tests are about types and roles, not the trial's smaller limits (TrialLimitsTest).
    SubscriptionEntry::create([
        'business_id' => $b->id, 'type' => 'subscription', 'plan_id' => $b->plan_id, 'billing_cycle' => 'annual',
        'period_start' => now()->subDay()->toDateString(), 'period_end' => now()->addYear()->toDateString(),
        'amount' => 1, 'payment_method' => 'cash', 'paid_at' => now()->subDay()->toDateString(),
    ]);
    BusinessContext::run($b, fn () => BusinessDefaults::seed($type));

    return $b;
}

function btgAdmin(Business $b): User
{
    return BusinessContext::run($b, fn () => User::factory()->admin()->create(['business_id' => $b->id]));
}

function btgActAs(User $user): void
{
    app('auth')->forgetGuards();
    Permissions::forget();
    Sanctum::actingAs($user);
}

beforeEach(fn () => Permissions::forget());

// ── Route gate ──────────────────────────────────────────────────────────────

it('refuses every retail route to a vehicle business admin with business_type_mismatch', function () {
    btgActAs(btgAdmin(btgBusiness('vehicle')));

    $exercised = 0;
    $skipped = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        // The retail engine is shared by retail and stationery (stationery spec, 18 Dec 2026).
        if (! in_array('business-type:retail,stationery', $route->gatherMiddleware(), true)) {
            continue;
        }
        $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            // Only exercise URLs that resolve to this very route.
            try {
                $matched = Route::getRoutes()->match(Request::create($uri, $method));
            } catch (Throwable) {
                $matched = null;
            }
            if ($matched?->uri() !== $route->uri()) {
                $skipped[] = "{$method} {$uri}";

                continue;
            }

            $res = $this->json($method, $uri);
            expect([$res->status(), $res->json()])->toBe([403, BTG_MISMATCH], "{$method} {$uri}");
            $exercised++;
        }
    }

    if ($skipped !== []) {
        fwrite(STDERR, "\nBusinessTypeGate sweep skipped (unresolvable): ".implode(', ', $skipped)."\n");
    }
    expect($exercised)->toBeGreaterThanOrEqual(80);
});

it('refuses a vehicle route to a retail business and lets a vehicle business and the super admin through', function () {
    Route::middleware(['api', 'auth:sanctum', 'business-access', 'business-type:vehicle'])
        ->get('/api/v1/btg-vehicle-probe', fn () => response()->json(['ok' => true]));

    btgActAs(btgAdmin(btgBusiness('retail')));
    $this->getJson('/api/v1/btg-vehicle-probe')->assertStatus(403)->assertExactJson(BTG_MISMATCH);

    btgActAs(btgAdmin(btgBusiness('vehicle')));
    $this->getJson('/api/v1/btg-vehicle-probe')->assertOk()->assertExactJson(['ok' => true]);

    btgActAs(User::factory()->superAdmin()->create());
    $this->getJson('/api/v1/btg-vehicle-probe')->assertOk();
});

it('serves the shared routes to both business types', function (string $type) {
    btgActAs(btgAdmin(btgBusiness($type)));

    foreach (['/api/v1/business/subscription', '/api/v1/users', '/api/v1/permissions', '/api/v1/roles', '/api/v1/payment-methods'] as $uri) {
        $this->getJson($uri)->assertOk();
    }
    $this->putJson('/api/v1/business/settings', ['display_name' => 'BTG Renamed'])->assertOk();
})->with(['retail', 'vehicle']);

it('shows a vehicle business its plan with max_vehicles and the plan type', function () {
    btgActAs(btgAdmin(btgBusiness('vehicle')));

    $this->getJson('/api/v1/business/subscription')->assertOk()
        ->assertJsonPath('plan.code', 'veh_starter')
        ->assertJsonPath('plan.business_type', 'vehicle')
        ->assertJsonPath('plan.max_vehicles', 5)
        ->assertJsonPath('plan.max_users', 3);
});

it('still serves the retail routes to a retail business', function () {
    btgActAs(btgAdmin(btgBusiness('retail')));

    $this->getJson('/api/v1/stock/alerts/low')->assertOk();
    $this->getJson('/api/v1/distributions/pending')->assertOk();
    $this->getJson('/api/v1/dashboard')->assertOk();
});

// ── Permissions by type ─────────────────────────────────────────────────────

it('gives a vehicle admin only the Fleet and shared keys', function () {
    btgActAs(btgAdmin(btgBusiness('vehicle')));

    expect(Permissions::keysForType('vehicle'))->toBe(BTG_VEHICLE_KEYS);
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.permissions', BTG_VEHICLE_KEYS);

    $data = $this->getJson('/api/v1/permissions')->assertOk()->json('data');
    expect(array_column($data['permissions'], 'key'))->toBe(BTG_VEHICLE_KEYS)
        ->and($data['groups'])->toBe(['People', 'Business', 'Fleet', 'Rent'])
        ->and(array_column($data['base_roles'], 'key'))->toBe(['admin'])
        ->and($data['base_roles'][0]['grantable'])->toBe(BTG_VEHICLE_KEYS)
        ->and($data['base_roles'][0]['fixed'])->toBe([]);

    $roles = $this->getJson('/api/v1/roles')->assertOk()->json('data');
    expect(array_column($roles, 'name'))->toBe(['Administrator'])
        ->and($roles[0]['permissions'])->toBe(BTG_VEHICLE_KEYS);
});

it('never shows Fleet keys to a retail business', function () {
    $admin = btgAdmin(btgBusiness('retail'));
    btgActAs($admin);

    $retail = Permissions::keysForType('retail');
    expect($retail)->not->toContain('fleet.view')
        ->and(Permissions::for($admin))->toBe($retail);
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.permissions', $retail);

    $data = $this->getJson('/api/v1/permissions')->assertOk()->json('data');
    expect(array_column($data['permissions'], 'key'))->toBe($retail)
        ->and($data['groups'])->not->toContain('Fleet');
});

it('tags every permission key with its business types', function () {
    foreach (Permissions::ALL as $key => $def) {
        $expected = match (true) {
            in_array($key, ['users.manage', 'roles.manage', 'settings.manage'], true) => ['retail', 'vehicle', 'stationery'],
            in_array($key, ['services.manage', 'equipment.manage', 'counters.record', 'counters.review', 'wastage.record', 'wastage.approve', 'orders.manage', 'orders.cancel'], true) => ['stationery'],
            str_starts_with($key, 'fleet.') || str_starts_with($key, 'rent.') || in_array($key, ['drivers.manage', 'assignments.manage', 'payments.record', 'payments.approve', 'payments.void', 'suspensions.approve', 'contracts.approve'], true) => ['vehicle'],
            default => ['retail', 'stationery'],
        };
        expect($def['types'])->toBe($expected, $key);
    }

    foreach (['fleet.view', 'fleet.manage', 'drivers.manage', 'assignments.manage'] as $key) {
        expect(Permissions::ALL[$key]['group'])->toBe('Fleet')
            ->and(Permissions::ALL[$key]['allowed_bases'])->toBe(['admin'])
            ->and(Permissions::DEFAULTS['admin'])->toContain($key);
    }
    expect(Permissions::ALL['fleet.view']['label'])->toBe('View vehicles, drivers and assignments')
        ->and(Permissions::ALL['fleet.manage']['label'])->toBe('Add and edit vehicles and vehicle types')
        ->and(Permissions::ALL['drivers.manage']['label'])->toBe('Add and edit drivers and guarantors')
        ->and(Permissions::ALL['assignments.manage']['label'])->toBe('Assign drivers to vehicles')
        ->and(Permissions::GROUPS)->toContain('Fleet');
});

// ── Role writes ─────────────────────────────────────────────────────────────

it('refuses keys of another business type in a role', function (string $type, string $key) {
    btgActAs(btgAdmin(btgBusiness($type)));

    $this->postJson('/api/v1/roles', ['name' => 'BTG Role', 'base_role' => 'admin', 'permissions' => [$key]])
        ->assertStatus(422)->assertJsonValidationErrors('permissions');
})->with([
    'retail key in a vehicle business' => ['vehicle', 'sales.record'],
    'fleet key in a retail business' => ['retail', 'fleet.view'],
]);

it('refuses a non-admin base role in a vehicle business', function (string $base) {
    btgActAs(btgAdmin(btgBusiness('vehicle')));

    $this->postJson('/api/v1/roles', ['name' => 'BTG Role', 'base_role' => $base, 'permissions' => []])
        ->assertStatus(422)->assertJsonValidationErrors('base_role');
})->with(['seller', 'store_keeper']);

it('creates a narrowed Fleet role in a vehicle business', function () {
    $b = btgBusiness('vehicle');
    btgActAs(btgAdmin($b));

    $data = $this->postJson('/api/v1/roles', ['name' => 'Collection Officer', 'base_role' => 'admin', 'permissions' => ['fleet.view']])
        ->assertCreated()->json('data');

    expect($data['permissions'])->toBe(['fleet.view'])
        ->and(BusinessContext::run($b, fn () => Role::find($data['id'])->permissions))->toBe(['fleet.view']);
});

// ── User writes ─────────────────────────────────────────────────────────────

function btgUserPayload(array $extra = []): array
{
    return $extra + ['name' => 'BTG User', 'email' => 'btg-'.uniqid().'@example.com', 'password' => 'secret-pass-1'];
}

it('refuses a store keeper or seller user in a vehicle business', function (string $base) {
    btgActAs(btgAdmin(btgBusiness('vehicle')));

    $this->postJson('/api/v1/users', btgUserPayload(['role' => $base]))
        ->assertStatus(422)->assertJsonValidationErrors('role');
})->with(['store_keeper', 'seller']);

it('refuses a shop on a vehicle business user', function () {
    $b = btgBusiness('vehicle');
    btgActAs(btgAdmin($b));
    $location = BusinessContext::run($b, fn () => Location::create(['name' => 'BTG Store', 'type' => 'store']));

    $this->postJson('/api/v1/users', btgUserPayload(['role' => 'admin', 'location_id' => $location->id]))
        ->assertStatus(422)->assertJsonValidationErrors('location_id');
});

it('creates an admin-based user in a vehicle business, on a custom role too', function () {
    $b = btgBusiness('vehicle');
    btgActAs(btgAdmin($b));
    $officer = BusinessContext::run($b, fn () => Role::create(['name' => 'Officer', 'base_role' => 'admin', 'permissions' => ['fleet.view'], 'is_builtin' => false]));

    $this->postJson('/api/v1/users', btgUserPayload(['role' => 'admin']))->assertCreated();
    $id = $this->postJson('/api/v1/users', btgUserPayload(['role_id' => $officer->id]))->assertCreated()->json('data.id');

    $user = User::withoutGlobalScopes()->find($id);
    expect(Permissions::for($user))->toBe(['fleet.view']);
});

it('refuses moving a vehicle business user to a shop', function () {
    $b = btgBusiness('vehicle');
    btgActAs(btgAdmin($b));
    $other = btgAdmin($b);
    $location = BusinessContext::run($b, fn () => Location::create(['name' => 'BTG Store', 'type' => 'store']));

    $this->putJson("/api/v1/users/{$other->id}", ['location_id' => $location->id])
        ->assertStatus(422)->assertJsonValidationErrors('location_id');
    $this->putJson("/api/v1/users/{$other->id}", ['role' => 'seller'])
        ->assertStatus(422)->assertJsonValidationErrors('role');
});

// ── Defaults ────────────────────────────────────────────────────────────────

it('seeds a vehicle business with the Administrator, the payment methods and the vehicle types', function () {
    $b = btgBusiness('vehicle');
    BusinessContext::run($b, fn () => BusinessDefaults::seed('vehicle')); // idempotent

    [$roles, $methods, $types] = BusinessContext::run($b, fn () => [
        Role::orderBy('id')->get(['name', 'base_role', 'is_builtin', 'permissions'])->toArray(),
        PaymentMethod::count(),
        VehicleType::orderBy('id')->pluck('name')->all(),
    ]);

    expect($roles)->toBe([['name' => 'Administrator', 'base_role' => 'admin', 'is_builtin' => true, 'permissions' => []]])
        ->and($methods)->toBe(5)
        ->and($types)->toBe(['Motorcycle', 'Bajaj', 'Coaster']);
});

it('seeds a retail business exactly as before, with no vehicle types', function () {
    $b = btgBusiness('retail');

    expect(BusinessContext::run($b, fn () => [Role::count(), PaymentMethod::count(), VehicleType::count()]))->toBe([3, 5, 0]);
});
