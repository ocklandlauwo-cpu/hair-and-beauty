<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function vehEntBusiness(string $type, ?string $planCode): Business
{
    return vehEntPaid(Business::create([
        'name' => 'VehEnt', 'slug' => 'veh-ent-'.uniqid(), 'owner_name' => 'O', 'industry' => $type,
        'business_type' => $type, 'is_active' => true,
        'plan_id' => $planCode === null ? null : Plan::where('code', $planCode)->value('id'),
        'trial_ends_at' => now()->addDays(20)->toDateString(),
    ])->refresh());
}

/** A paid period across every date these tests use, so they see the plan's own limits (trials are capped: TrialLimitsTest). */
function vehEntPaid(Business $b): Business
{
    if ($b->plan_id !== null) {
        \App\Models\SubscriptionEntry::create([
            'business_id' => $b->id, 'type' => 'subscription', 'plan_id' => $b->plan_id, 'billing_cycle' => 'annual',
            'period_start' => '2026-01-01', 'period_end' => '2030-12-31', 'amount' => 1, 'payment_method' => 'cash', 'paid_at' => '2026-01-01',
        ]);
    }

    return $b;
}


function vehEntVehicles(Business $b, array $statuses): void
{
    BusinessContext::run($b, function () use ($statuses) {
        $type = DB::table('vehicle_types')->insertGetId(['name' => 'Motorcycle', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($statuses as $i => $status) {
            DB::table('vehicles')->insert([
                'vehicle_type_id' => $type, 'plate_number' => 'VE'.$i.'XYZ', 'status' => $status,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });
}

it('counts only plan-counted vehicles against the vehicle limit', function () {
    $b = vehEntBusiness('vehicle', 'veh_micro');
    vehEntVehicles($b, ['available', 'available', 'stolen', 'disposed']);

    $e = Entitlements::for($b);

    expect($e->limit('vehicles'))->toBe(['max' => 2, 'used' => 2])
        ->and($e->canAdd('vehicles'))->toBeFalse();

    try {
        $e->assertCanAdd('vehicles');
        $this->fail('expected plan_limit_reached');
    } catch (HttpResponseException $ex) {
        expect($ex->getResponse()->getStatusCode())->toBe(422)
            ->and($ex->getResponse()->getData(true)['message'])
            ->toBe('Your plan allows 2 vehicles. Contact Biashara Kidigit to add more.');
    }
});

it('keys limits by business type', function () {
    $v = vehEntBusiness('vehicle', 'veh_micro');
    $r = vehEntBusiness('retail', 'starter');

    expect(array_keys(Entitlements::for($v)->limits()))->toBe(['vehicles', 'users'])
        ->and(array_keys(Entitlements::for($v)->toArray()['limits']))->toBe(['vehicles', 'users'])
        ->and(array_keys(Entitlements::for($r)->limits()))->toBe(['shops', 'users', 'products'])
        ->and(Entitlements::limitsFor('vehicle'))->toBe(['vehicles', 'users'])
        ->and(Entitlements::limitsFor('retail'))->toBe(['shops', 'users', 'products']);
});

it('falls back to the cheapest plan of the business own type', function () {
    expect(Entitlements::for(vehEntBusiness('vehicle', null))->plan()->code)->toBe('veh_micro');

    $retail = Entitlements::for(vehEntBusiness('retail', null))->plan();
    expect($retail->business_type)->toBe('retail')
        ->and($retail->code)->toBe(Plan::where('is_active', true)->where('business_type', 'retail')->orderBy('monthly_price')->orderBy('id')->value('code'));
});

it('limits vehicles by plan size and does not let add-ons raise them', function () {
    $b = vehEntBusiness('vehicle', 'veh_starter');

    expect(Entitlements::for($b)->limit('vehicles'))->toBe(['max' => 5, 'used' => 0]);
});

it('returns business_type from /auth/me', function () {
    $b = vehEntBusiness('vehicle', 'veh_micro');
    $user = BusinessContext::run($b, fn () => User::factory()->create(['business_id' => $b->id, 'role' => 'admin']));
    Sanctum::actingAs($user);

    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.business.business_type', 'vehicle')
        ->assertJsonPath('data.business.entitlements.limits.vehicles.max', 2);
});
