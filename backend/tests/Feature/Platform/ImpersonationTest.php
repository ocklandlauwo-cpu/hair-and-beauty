<?php

use App\Models\Business;
use App\Models\ImpersonationLog;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

/** Bearer headers for a fresh token of $user; guards are reset so each request authenticates on its own token. */
function impHeaders(User $user): array
{
    Auth::forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken, 'User-Agent' => 'ImpTest/1.0'];
}

/** Like a fresh production request: no guard state and no business context left over. */
function impBearer(string $token): array
{
    Auth::forgetGuards();
    BusinessContext::set(null);

    return ['Authorization' => 'Bearer '.$token];
}

/** Creates a business through the wizard; returns [Business, admin User]. */
function impCreateBusiness(): array
{
    $u = uniqid();
    $id = test()->postJson('/api/v1/platform/businesses', [
        'name' => "Imp Biz {$u}",
        'industry' => 'retail',
        'contact_phone' => '0754 000 111',
        'owner_name' => 'Jane Owner',
        'contact_email' => "imp-owner-{$u}@example.com",
        'plan_id' => Plan::where('code', 'business')->value('id'),
        'start' => 'trial',
        'admin' => ['name' => 'Imp Admin', 'email' => "imp-admin-{$u}@example.com", 'password' => 'secret-pass-1'],
        'business_type' => 'retail', 'store_name' => 'Main Store',
        'shops' => ['Imp Shop'],
    ], impHeaders(User::factory()->superAdmin()->create()))->assertCreated()->json('data.id');

    $business = Business::findOrFail($id);
    $admin = User::withoutGlobalScopes()->where('business_id', $id)->where('role', 'admin')->firstOrFail();

    return [$business, $admin];
}

function impStart(Business $business, User $target, ?User $super = null)
{
    return test()->postJson(
        "/api/v1/platform/businesses/{$business->id}/impersonate",
        ['user_id' => $target->id],
        impHeaders($super ?? User::factory()->superAdmin()->create()),
    );
}

it('only a super admin can start', function () {
    [$business, $admin] = impCreateBusiness();

    $this->postJson("/api/v1/platform/businesses/{$business->id}/impersonate", ['user_id' => $admin->id], impHeaders(User::factory()->admin()->create()))
        ->assertForbidden();
    Auth::forgetGuards();
    $this->postJson("/api/v1/platform/businesses/{$business->id}/impersonate", ['user_id' => $admin->id])
        ->assertUnauthorized();
    expect(ImpersonationLog::where('business_id', $business->id)->count())->toBe(0);
});

it('refuses an inactive business, a seller, an inactive admin and another business admin', function () {
    [$business, $admin] = impCreateBusiness();
    $seller = User::factory()->seller()->create(['business_id' => $business->id, 'location_id' => null]);
    $inactiveAdmin = User::factory()->admin()->create(['business_id' => $business->id, 'is_active' => false]);
    $otherAdmin = User::factory()->admin()->create(); // business 1

    impStart($business, $seller)->assertUnprocessable()->assertJsonValidationErrors(['user_id']);
    impStart($business, $inactiveAdmin)->assertUnprocessable()->assertJsonValidationErrors(['user_id']);
    impStart($business, $otherAdmin)->assertUnprocessable()->assertJsonValidationErrors(['user_id']);

    $business->update(['is_active' => false]);
    impStart($business, $admin)->assertUnprocessable();

    expect(ImpersonationLog::where('business_id', $business->id)->count())->toBe(0)
        ->and(PersonalAccessToken::where('name', 'impersonation')->where('tokenable_id', $admin->id)->count())->toBe(0);
});

it('prefers users on the built-in Administrator role over a restricted admin-based custom role', function () {
    [$business, $admin] = impCreateBusiness();
    $limited = BusinessContext::run($business, fn () => Role::create([
        'name' => 'Limited Admin', 'base_role' => 'admin', 'permissions' => ['stock.view'], 'is_builtin' => false,
    ]));
    $custom = User::factory()->admin()->create(['business_id' => $business->id, 'name' => 'Aaron Custom']);
    $custom->forceFill(['role_id' => $limited->id])->save();
    $builtinId = BusinessContext::run($business, fn () => Role::where('is_builtin', true)->where('base_role', 'admin')->value('id'));
    expect($admin->fresh()->role_id)->toBe($builtinId);

    // A built-in Administrator is active: only they can be chosen, and the list says so.
    impStart($business, $custom)->assertUnprocessable()->assertJsonValidationErrors(['user_id']);
    $users = collect($this->getJson("/api/v1/platform/businesses/{$business->id}", impHeaders(User::factory()->superAdmin()->create()))
        ->assertOk()->json('data.users'))->keyBy('id');
    expect($users[$admin->id]['can_impersonate'])->toBeTrue()
        ->and($users[$custom->id]['can_impersonate'])->toBeFalse();
    impStart($business, $admin)->assertOk()->assertJsonPath('data.user.id', $admin->id);

    // No active built-in Administrator left: fall back to the admin-based custom role.
    $admin->forceFill(['is_active' => false])->save();
    impStart($business, $custom)->assertOk()->assertJsonPath('data.user.id', $custom->id);
    $users = collect($this->getJson("/api/v1/platform/businesses/{$business->id}", impHeaders(User::factory()->superAdmin()->create()))
        ->assertOk()->json('data.users'))->keyBy('id');
    expect($users[$custom->id]['can_impersonate'])->toBeTrue()
        ->and($users[$admin->id]['can_impersonate'])->toBeFalse();
});

it('issues a 120-minute impersonation token for the admin and logs it', function () {
    [$business, $admin] = impCreateBusiness();
    $super = User::factory()->superAdmin()->create();

    $res = impStart($business, $admin, $super)->assertOk()
        ->assertJsonPath('data.user.id', $admin->id)
        ->assertJsonPath('data.user.role', 'admin')
        ->assertJsonPath('data.user.business.id', $business->id)
        ->assertJsonPath('data.business.id', $business->id)
        ->assertJsonPath('data.business.name', $business->name)
        ->assertJsonStructure(['data' => ['token', 'user', 'business' => ['id', 'name'], 'expires_at']]);

    $token = PersonalAccessToken::findToken($res->json('data.token'));
    expect($token->name)->toBe('impersonation')
        ->and($token->tokenable_id)->toBe($admin->id)
        ->and((int) round(now()->diffInMinutes($token->expires_at)))->toBe(120)
        ->and($res->json('data.expires_at'))->toBe($token->expires_at->toJSON());

    $log = ImpersonationLog::where('token_id', $token->id)->sole();
    expect($log->super_admin_id)->toBe($super->id)
        ->and($log->business_id)->toBe($business->id)
        ->and($log->user_id)->toBe($admin->id)
        ->and($log->started_at)->not->toBeNull()
        ->and($log->ended_at)->toBeNull()
        ->and($log->ip)->toBe('127.0.0.1')
        ->and($log->user_agent)->toBe('ImpTest/1.0');
});

it('the token works on the business data and is refused on /platform', function () {
    $ownProduct = Product::query()->value('id'); // business 1 data (dev DB) must not leak in
    [$business, $admin] = impCreateBusiness();
    $token = impStart($business, $admin)->assertOk()->json('data.token');

    $res = $this->getJson('/api/v1/products', impBearer($token))->assertOk();
    $ids = collect($res->json('data'))->pluck('id');
    expect($ownProduct === null || ! $ids->contains($ownProduct))->toBeTrue();

    $this->getJson('/api/v1/auth/me', impBearer($token))->assertOk()
        ->assertJsonPath('data.id', $admin->id)
        ->assertJsonPath('data.business.id', $business->id)
        ->assertJsonStructure(['data' => ['impersonation' => ['expires_at']]]);

    $this->getJson('/api/v1/platform/businesses', impBearer($token))->assertForbidden();
    $this->postJson("/api/v1/platform/businesses/{$business->id}/impersonate", ['user_id' => $admin->id], impBearer($token))
        ->assertForbidden();
});

it('/auth/me reports no impersonation for a normal token', function () {
    $headers = impHeaders(User::factory()->admin()->create());

    $data = $this->getJson('/api/v1/auth/me', $headers)->assertOk()->json('data');
    expect($data)->toHaveKey('impersonation')->and($data['impersonation'])->toBeNull();
});

it('the token is refused after 120 minutes', function () {
    [$business, $admin] = impCreateBusiness();
    $token = impStart($business, $admin)->assertOk()->json('data.token');

    $this->travel(119)->minutes();
    $this->getJson('/api/v1/auth/me', impBearer($token))->assertOk();

    $this->travel(2)->minutes();
    $this->getJson('/api/v1/auth/me', impBearer($token))->assertUnauthorized();
    $this->getJson('/api/v1/products', impBearer($token))->assertUnauthorized();
});

it('end revokes the token and sets ended_at', function () {
    [$business, $admin] = impCreateBusiness();
    $super = User::factory()->superAdmin()->create();
    $superHeaders = impHeaders($super);
    $token = impStart($business, $admin, $super)->assertOk()->json('data.token');
    $tokenId = PersonalAccessToken::findToken($token)->id;

    $this->postJson('/api/v1/auth/impersonation/end', [], impBearer($token))->assertOk();

    expect(PersonalAccessToken::find($tokenId))->toBeNull()
        ->and(ImpersonationLog::where('token_id', $tokenId)->sole()->ended_at)->not->toBeNull();
    $this->getJson('/api/v1/auth/me', impBearer($token))->assertUnauthorized();

    // The Super Admin's own token survives the round-trip.
    Auth::forgetGuards();
    $this->getJson('/api/v1/platform/businesses', $superHeaders)->assertOk();
});

it('end can be called even when the business is read-only', function () {
    [$business, $admin] = impCreateBusiness();
    $token = impStart($business, $admin)->assertOk()->json('data.token');
    $business->update(['trial_ends_at' => now('Africa/Dar_es_Salaam')->subDays(30)->toDateString()]);

    $this->postJson('/api/v1/categories', ['name' => 'Imp RO '.uniqid()], impBearer($token))
        ->assertForbidden()->assertJsonPath('code', 'subscription_read_only');
    $this->postJson('/api/v1/auth/impersonation/end', [], impBearer($token))->assertOk();
});

it('end refuses a normal token and leaves it working', function () {
    $headers = impHeaders(User::factory()->admin()->create());

    $this->postJson('/api/v1/auth/impersonation/end', [], $headers)->assertUnprocessable();
    Auth::forgetGuards();
    $this->getJson('/api/v1/auth/me', $headers)->assertOk();
});

it('logging out of an impersonation session also sets ended_at', function () {
    [$business, $admin] = impCreateBusiness();
    $token = impStart($business, $admin)->assertOk()->json('data.token');
    $tokenId = PersonalAccessToken::findToken($token)->id;

    $this->postJson('/api/v1/auth/logout', [], impBearer($token))->assertOk();

    expect(PersonalAccessToken::find($tokenId))->toBeNull()
        ->and(ImpersonationLog::where('token_id', $tokenId)->sole()->ended_at)->not->toBeNull();
    $this->getJson('/api/v1/auth/me', impBearer($token))->assertUnauthorized();
});
