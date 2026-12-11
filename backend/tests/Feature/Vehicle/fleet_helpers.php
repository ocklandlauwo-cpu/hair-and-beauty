<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\Role;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use App\Support\BusinessContext;
use App\Support\BusinessDefaults;
use App\Support\Permissions;
use Laravel\Sanctum\Sanctum;

/* Shared helpers of the Task 6 vehicle API tests (VehicleApiTest, VehicleStatusTest). */

function fltBusiness(string $plan = 'veh_standard'): Business
{
    $b = Business::create([
        'name' => 'FLT', 'slug' => 'flt-'.uniqid(), 'owner_name' => 'O', 'industry' => 'vehicle',
        'business_type' => 'vehicle', 'is_active' => true,
        'plan_id' => Plan::where('code', $plan)->value('id'),
        'trial_ends_at' => now()->addDays(20)->toDateString(),
    ])->refresh();
    BusinessContext::run($b, fn () => BusinessDefaults::seed('vehicle'));

    return $b;
}

function fltActAs(Business $b, ?array $permissions = null): User
{
    $user = BusinessContext::run($b, function () use ($b, $permissions) {
        $attrs = ['business_id' => $b->id];
        if ($permissions !== null) {
            $attrs['role_id'] = Role::create(['name' => 'Custom '.uniqid(), 'base_role' => 'admin', 'permissions' => $permissions, 'is_builtin' => false])->id;
        }

        return User::factory()->admin()->create($attrs);
    });
    app('auth')->forgetGuards();
    Permissions::forget();
    Sanctum::actingAs($user);

    return $user;
}

function fltType(Business $b, string $name = 'Motorcycle', bool $active = true): VehicleType
{
    return BusinessContext::run($b, fn () => tap(VehicleType::firstOrCreate(['name' => $name]), fn ($t) => $t->update(['is_active' => $active])));
}

function fltVehicle(Business $b, VehicleType $type, string $plate, string $status = 'available'): Vehicle
{
    return BusinessContext::run($b, fn () => Vehicle::create(['vehicle_type_id' => $type->id, 'plate_number' => $plate, 'status' => $status]));
}

function fltPayload(VehicleType $type, array $over = []): array
{
    return array_merge(['vehicle_type_id' => $type->id, 'plate_number' => 'MC 123 ABC', 'make' => 'Honda', 'model' => 'CG125'], $over);
}

