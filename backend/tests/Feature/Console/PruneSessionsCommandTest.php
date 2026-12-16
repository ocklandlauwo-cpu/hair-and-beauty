<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\DriverPortalToken;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

require_once __DIR__.'/../Vehicle/fleet_helpers.php';

it('closes expired impersonation logs and deletes expired staff and driver tokens', function () {
    $user = User::withoutGlobalScopes()->where('business_id', 1)->firstOrFail();
    $super = User::withoutGlobalScopes()->where('role', 'super_admin')->first()
        ?? User::factory()->create(['role' => 'super_admin', 'business_id' => null, 'location_id' => null]);

    $old = DB::table('impersonation_logs')->insertGetId([
        'super_admin_id' => $super->id, 'business_id' => 1, 'user_id' => $user->id,
        'started_at' => now()->subHours(5), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $fresh = DB::table('impersonation_logs')->insertGetId([
        'super_admin_id' => $super->id, 'business_id' => 1, 'user_id' => $user->id,
        'started_at' => now()->subMinutes(10), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $expired = $user->createToken('old', ['*'], now()->subMinute())->accessToken->id;
    $live = $user->createToken('live', ['*'], now()->addHour())->accessToken->id;
    $forever = $user->createToken('forever')->accessToken->id;

    $b = fltBusiness();
    $driver = BusinessContext::run($b, fn () => Driver::create(['full_name' => 'Prune', 'phone' => '255712009999']));
    DriverPortalToken::create(['business_id' => $b->id, 'driver_id' => $driver->id, 'token_hash' => str_repeat('a', 64), 'expires_at' => now()->subMinute()]);
    DriverPortalToken::create(['business_id' => $b->id, 'driver_id' => $driver->id, 'token_hash' => str_repeat('b', 64), 'expires_at' => now()->addDay()]);

    $this->artisan('auth:prune-sessions')->assertSuccessful();

    $closed = DB::table('impersonation_logs')->where('id', $old)->first();
    expect($closed->ended_at)->not->toBeNull()
        ->and(strtotime($closed->ended_at) - strtotime($closed->started_at))->toBe(120 * 60)
        ->and(DB::table('impersonation_logs')->where('id', $fresh)->value('ended_at'))->toBeNull()
        ->and(PersonalAccessToken::find($expired))->toBeNull()
        ->and(PersonalAccessToken::find($live))->not->toBeNull()
        ->and(PersonalAccessToken::find($forever))->not->toBeNull()
        ->and(DriverPortalToken::where('driver_id', $driver->id)->pluck('token_hash')->all())->toBe([str_repeat('b', 64)]);
});
