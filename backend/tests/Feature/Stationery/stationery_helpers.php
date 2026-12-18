<?php

use App\Models\Business;
use App\Models\Location;
use App\Models\Plan;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;

/* Shared helpers of the stationery tests. */

/** Signs $user in the way the rest of the suite does (the database context then follows the user). */
function stHeaders(User $user): array
{
    Auth::forgetGuards();
    Permissions::forget();
    Sanctum::actingAs($user);

    return [];
}

function stSuper(): array
{
    return stHeaders(User::factory()->superAdmin()->create());
}

function stPayload(array $over = []): array
{
    $u = uniqid();

    return array_replace([
        'business_type' => 'stationery',
        'name' => "Stationery {$u}", 'industry' => 'stationery', 'contact_phone' => '0754 000 222', 'owner_name' => 'Owner',
        'plan_id' => Plan::where('code', 'stat_business')->value('id'), 'start' => 'trial',
        'admin' => ['name' => 'Admin', 'email' => "st-{$u}@example.com", 'password' => 'secret-pass-1'],
        'store_name' => 'Main Store', 'shops' => ['Mbagala Shop', 'Kariakoo Shop'],
    ], $over);
}

/** @return array{0: Business, 1: User} */
function stCreate(array $over = []): array
{
    $id = test()->postJson('/api/v1/platform/businesses', stPayload($over), stSuper())->assertCreated()->json('data.id');
    $b = Business::findOrFail($id);
    $admin = User::withoutGlobalScopes()->where('business_id', $b->id)->firstOrFail();

    return [$b, $admin];
}

function stLocations(Business $b): array
{
    return BusinessContext::run($b, fn () => Location::orderBy('type')->orderBy('name')->get(['name', 'type'])->map(fn ($l) => "{$l->type}:{$l->name}")->all());
}
