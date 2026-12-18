<?php

use App\Models\Business;
use App\Models\Plan;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

const VEHICLE_PLANS = [
    // code => [name, max_vehicles, monthly, annual, sms, max_users]
    'veh_micro' => ['Micro', 2, 5000, 50000, 60, 1],
    'veh_starter' => ['Starter', 5, 10000, 100000, 150, 3],
    'veh_standard' => ['Standard', 10, 20000, 200000, 300, 5],
    'veh_professional' => ['Professional', 30, 45000, 450000, 900, 30],
    'veh_business' => ['Business', 50, 75000, 750000, 1500, 50],
    'veh_enterprise' => ['Enterprise', 100, 130000, 1300000, 3000, 100],
];

function insertPlan(array $overrides = []): void
{
    DB::connection('pgsql_owner')->table('plans')->insert(array_merge([
        'code' => 'tmp_'.uniqid(), 'name' => 'Tmp', 'monthly_price' => 1, 'annual_price' => 1,
        'max_shops' => 0, 'max_users' => 1, 'features' => '[]', 'is_active' => true,
        'created_at' => now(), 'updated_at' => now(),
    ], $overrides));
}

it('has the type constants and isVehicle helper', function () {
    expect(Business::TYPES)->toBe(['retail', 'vehicle', 'stationery'])
        ->and(Plan::TYPES)->toBe(['retail', 'vehicle', 'stationery'])
        ->and((new Business(['business_type' => 'vehicle']))->isVehicle())->toBeTrue()
        ->and((new Business(['business_type' => 'retail']))->isVehicle())->toBeFalse();
});

it('reads existing businesses and plans as retail', function () {
    expect(Business::findOrFail(1)->business_type)->toBe('retail');

    foreach (['starter', 'business', 'professional'] as $code) {
        $plan = Plan::where('code', $code)->firstOrFail();
        expect($plan->business_type)->toBe('retail')->and($plan->max_vehicles)->toBeNull();
    }
});

it('seeds the six vehicle plans with exact values', function () {
    foreach (VEHICLE_PLANS as $code => [$name, $vehicles, $monthly, $annual, $sms, $users]) {
        $plan = Plan::where('code', $code)->firstOrFail();

        expect($plan->name)->toBe($name)
            ->and($plan->business_type)->toBe('vehicle')
            ->and($plan->max_vehicles)->toBe($vehicles)
            ->and((float) $plan->monthly_price)->toBe((float) $monthly)
            ->and((float) $plan->annual_price)->toBe((float) $annual)
            ->and($plan->sms_per_month)->toBe($sms)
            ->and($plan->max_users)->toBe($users)
            ->and($plan->max_shops)->toBe(0)
            ->and($plan->max_products)->toBeNull()
            ->and($plan->features)->toBe([])
            ->and($plan->is_active)->toBeTrue();
    }
});

it('rejects an unknown business type', function () {
    expect(fn () => DB::connection('pgsql_owner')->table('businesses')->where('id', 1)->update(['business_type' => 'truck']))
        ->toThrow(QueryException::class);
    expect(fn () => insertPlan(['business_type' => 'truck']))->toThrow(QueryException::class);
});

it('rejects a vehicle plan without max_vehicles', function () {
    expect(fn () => insertPlan(['business_type' => 'vehicle', 'max_vehicles' => null]))->toThrow(QueryException::class);
});

it('rejects a retail plan with max_vehicles', function () {
    expect(fn () => insertPlan(['business_type' => 'retail', 'max_vehicles' => 5]))->toThrow(QueryException::class);
});
