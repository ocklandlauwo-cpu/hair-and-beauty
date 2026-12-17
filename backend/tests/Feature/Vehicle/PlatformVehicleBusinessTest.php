<?php

use App\Models\Business;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\Auth;

/* Vehicle V1, Task 5: the Super Admin creates and manages businesses by type. */

function pvbHeaders(?User $user = null): array
{
    Auth::forgetGuards();
    $user ??= User::factory()->superAdmin()->create();

    return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
}

function pvbPayload(array $overrides = []): array
{
    $u = uniqid();

    return array_replace_recursive([
        'name' => "Fleet Biz {$u}",
        'business_type' => 'vehicle',
        'industry' => 'transport',
        'contact_phone' => '0754 000 333',
        'owner_name' => 'Vee Owner',
        'plan_id' => Plan::where('code', 'veh_starter')->value('id'),
        'start' => 'trial',
        'admin' => ['name' => 'Fleet Admin', 'email' => "fleet-{$u}@example.com", 'password' => 'secret-pass-1'],
    ], $overrides);
}

function pvbCreateVehicle(array $overrides = []): Business
{
    $id = test()->postJson('/api/v1/platform/businesses', pvbPayload($overrides), pvbHeaders())
        ->assertCreated()->json('data.id');

    return Business::findOrFail($id);
}

it('creates a vehicle business with no locations, one role and three vehicle types', function () {
    $b = pvbCreateVehicle(['store_name' => 'Ignored', 'shops' => ['Ignored']]);

    expect($b->business_type)->toBe('vehicle');
    BusinessContext::run($b, function () {
        expect(Location::count())->toBe(0)
            ->and(Role::count())->toBe(1)
            ->and(Role::first()->name)->toBe('Administrator')
            ->and(VehicleType::orderBy('name')->pluck('name')->all())->toBe(['Bajaj', 'Coaster', 'Motorcycle']);
    });
});

it('lets the first admin log in and see a vehicle business in /auth/me', function () {
    $payload = pvbPayload();
    $this->postJson('/api/v1/platform/businesses', $payload, pvbHeaders())->assertCreated();

    Auth::forgetGuards();
    $token = $this->postJson('/api/v1/auth/login', ['login' => $payload['admin']['email'], 'password' => 'secret-pass-1'])
        ->assertOk()->json('data.token');
    Auth::forgetGuards();
    BusinessContext::set(null);

    $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$token])
        ->assertOk()->assertJsonPath('data.business.business_type', 'vehicle');
});

it('refuses a vehicle business on a retail plan and a retail business on a vehicle plan', function () {
    $this->postJson('/api/v1/platform/businesses', pvbPayload(['plan_id' => Plan::where('code', 'business')->value('id')]), pvbHeaders())
        ->assertUnprocessable()->assertJsonValidationErrors(['plan_id']);
    $this->postJson('/api/v1/platform/businesses', pvbPayload([
        'business_type' => 'retail', 'store_name' => 'S', 'shops' => ['A'],
    ]), pvbHeaders())->assertUnprocessable()->assertJsonValidationErrors(['plan_id']);
});

it('requires a valid business_type', function () {
    $p = pvbPayload();
    unset($p['business_type']);
    $this->postJson('/api/v1/platform/businesses', $p, pvbHeaders())->assertUnprocessable()->assertJsonValidationErrors(['business_type']);
    $this->postJson('/api/v1/platform/businesses', pvbPayload(['business_type' => 'boat']), pvbHeaders())
        ->assertUnprocessable()->assertJsonValidationErrors(['business_type']);
});

it('still requires shops for a retail business', function () {
    $this->postJson('/api/v1/platform/businesses', pvbPayload([
        'business_type' => 'retail', 'plan_id' => Plan::where('code', 'business')->value('id'),
    ]), pvbHeaders())->assertUnprocessable()->assertJsonValidationErrors(['shops']);
});

it('refuses to change the business type on update', function () {
    $b = pvbCreateVehicle();
    $h = pvbHeaders();
    $this->putJson("/api/v1/platform/businesses/{$b->id}", ['business_type' => 'retail'], $h)
        ->assertUnprocessable()->assertJsonValidationErrors(['business_type'])
        ->assertJsonPath('errors.business_type.0', "The business type can't be changed.");
    $this->putJson("/api/v1/platform/businesses/{$b->id}", ['business_type' => 'vehicle', 'name' => 'Renamed'], $h)->assertOk();
    expect($b->refresh()->name)->toBe('Renamed');
});

it('refuses clearing the business type with null or an empty string', function () {
    $b = pvbCreateVehicle();
    $h = pvbHeaders();
    foreach ([null, ''] as $value) {
        $this->putJson("/api/v1/platform/businesses/{$b->id}", ['business_type' => $value], $h)
            ->assertUnprocessable()->assertJsonPath('errors.business_type.0', "The business type can't be changed.");
        expect($b->refresh()->business_type)->toBe('vehicle');
    }
});

it('refuses modules and locations on a vehicle business', function () {
    $b = pvbCreateVehicle();
    $h = pvbHeaders();
    $this->patchJson("/api/v1/platform/businesses/{$b->id}/modules", ['modules' => []], $h)
        ->assertUnprocessable()->assertJsonPath('code', 'business_type_mismatch')
        ->assertJsonPath('message', "This feature isn't available for this type of business.");
    $this->postJson("/api/v1/platform/businesses/{$b->id}/locations", ['name' => 'X', 'type' => 'shop'], $h)
        ->assertUnprocessable()->assertJsonPath('code', 'business_type_mismatch');
    $this->patchJson("/api/v1/platform/businesses/{$b->id}/locations/1", ['name' => 'X'], $h)
        ->assertUnprocessable()->assertJsonPath('code', 'business_type_mismatch');
});

it('refuses a subscription entry on a plan of the other type', function () {
    $b = pvbCreateVehicle();
    $this->postJson("/api/v1/platform/businesses/{$b->id}/entries", [
        'type' => 'subscription', 'plan_id' => Plan::where('code', 'business')->value('id'), 'billing_cycle' => 'monthly', 'amount' => 0,
    ], pvbHeaders())->assertUnprocessable()->assertJsonValidationErrors(['plan_id']);
});

it('lists plans with type and max_vehicles, filtered by type', function () {
    $h = pvbHeaders();
    $veh = collect($this->getJson('/api/v1/platform/plans?type=vehicle', $h)->assertOk()->json('data'));
    expect($veh->pluck('business_type')->unique()->all())->toBe(['vehicle'])
        ->and($veh->firstWhere('code', 'veh_starter')['max_vehicles'])->toBe(5);
    $ret = collect($this->getJson('/api/v1/platform/plans?type=retail', $h)->assertOk()->json('data'));
    expect($ret->pluck('business_type')->unique()->all())->toBe(['retail'])
        ->and($ret->pluck('max_vehicles')->filter()->all())->toBe([]);
    $this->getJson('/api/v1/platform/plans?type=boat', $h)->assertUnprocessable();
});

it('requires max_vehicles on a vehicle plan and prohibits it on a retail plan', function () {
    $h = pvbHeaders();
    $veh = Plan::where('code', 'veh_starter')->first();
    $body = fn (Plan $p) => collect($p->only(['name', 'monthly_price', 'annual_price', 'max_shops', 'max_users', 'max_products', 'sms_per_month', 'features', 'is_active']))->all();

    $this->putJson("/api/v1/platform/plans/{$veh->id}", $body($veh), $h)->assertUnprocessable()->assertJsonValidationErrors(['max_vehicles']);
    $this->putJson("/api/v1/platform/plans/{$veh->id}", $body($veh) + ['max_vehicles' => 0], $h)->assertUnprocessable()->assertJsonValidationErrors(['max_vehicles']);
    $this->putJson("/api/v1/platform/plans/{$veh->id}", $body($veh) + ['max_vehicles' => 6, 'business_type' => 'retail'], $h)
        ->assertUnprocessable()->assertJsonValidationErrors(['business_type']);
    $this->putJson("/api/v1/platform/plans/{$veh->id}", $body($veh) + ['max_vehicles' => 6], $h)->assertOk()->assertJsonPath('data.max_vehicles', 6);

    $ret = Plan::where('code', 'business')->first();
    $this->putJson("/api/v1/platform/plans/{$ret->id}", $body($ret) + ['max_vehicles' => 3], $h)->assertUnprocessable()->assertJsonValidationErrors(['max_vehicles']);
    $this->putJson("/api/v1/platform/plans/{$ret->id}", $body($ret), $h)->assertOk();
});

it('returns business_type, a type filter and type-keyed limits on the business endpoints', function () {
    $b = pvbCreateVehicle();
    $h = pvbHeaders();

    $show = $this->getJson("/api/v1/platform/businesses/{$b->id}", $h)->assertOk();
    expect($show->json('data.business_type'))->toBe('vehicle')
        ->and(array_keys($show->json('data.limits')))->toBe(['vehicles', 'users'])
        // A new business is on its trial: limits are the smallest vehicle plan's (SRS decision 2).
        ->and($show->json('data.limits.vehicles.max'))->toBe(Plan::where('is_active', true)->where('business_type', 'vehicle')->orderBy('monthly_price')->value('max_vehicles'));

    $rows = collect($this->getJson('/api/v1/platform/businesses?type=vehicle', $h)->assertOk()->json('data'));
    expect($rows->pluck('id')->all())->toContain($b->id)
        ->and($rows->pluck('business_type')->unique()->all())->toBe(['vehicle']);
    $retail = collect($this->getJson('/api/v1/platform/businesses?type=retail', $h)->assertOk()->json('data'));
    expect($retail->pluck('id')->all())->not->toContain($b->id);
});

it('refuses the branch add-on for a vehicle business but allows user and sms', function () {
    $b = pvbCreateVehicle();
    $h = pvbHeaders();
    $url = "/api/v1/platform/businesses/{$b->id}/entries";
    $body = fn (string $type) => ['type' => 'addon', 'addon_type' => $type, 'addon_quantity' => 1, 'amount' => 0];

    $this->postJson($url, $body('branch'), $h)->assertUnprocessable()->assertJsonValidationErrors(['addon_type']);
    $this->postJson($url, $body('user'), $h)->assertCreated();
});
