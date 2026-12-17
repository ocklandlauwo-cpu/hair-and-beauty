<?php

use App\Models\User;
use App\Support\Totp;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

/* Two-step login (17 Dec 2026). Factory users have the password "password". */

// The rate limit (throttle:5,1, per IP) is covered by LoginThrottleTest; here it would cut the flows short.
beforeEach(function () {
    Cache::flush();
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
});

/** Turns two-step login on for $user through the API; returns [secret, recovery codes]. */
function tfEnable(User $user): array
{
    Sanctum::actingAs($user);
    $secret = test()->postJson('/api/v1/auth/two-factor/setup', ['password' => 'password'])->assertOk()->json('data.secret');
    $codes = test()->postJson('/api/v1/auth/two-factor/confirm', ['code' => Totp::codeAt($secret, Totp::step())])
        ->assertOk()->json('data.recovery_codes');
    app('auth')->forgetGuards();

    return [$secret, $codes];
}

function tfLogin(User $user): \Illuminate\Testing\TestResponse
{
    return test()->postJson('/api/v1/auth/login', ['login' => $user->email, 'password' => 'password']);
}

it('sets up with the password, confirms with a code and returns 10 recovery codes once', function () {
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);

    $this->getJson('/api/v1/auth/two-factor')->assertOk()
        ->assertJsonPath('data.enabled', false)->assertJsonPath('data.allowed', true);
    $this->postJson('/api/v1/auth/two-factor/setup', ['password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('password');

    $setup = $this->postJson('/api/v1/auth/two-factor/setup', ['password' => 'password'])->assertOk();
    $secret = $setup->json('data.secret');
    expect($setup->json('data.otpauth_uri'))->toStartWith('otpauth://totp/')->toContain("secret={$secret}");
    // Not on until confirmed.
    $this->getJson('/api/v1/auth/two-factor')->assertJsonPath('data.enabled', false);

    $this->postJson('/api/v1/auth/two-factor/confirm', ['code' => '000000'])->assertUnprocessable()->assertJsonValidationErrors('code');
    $codes = $this->postJson('/api/v1/auth/two-factor/confirm', ['code' => Totp::codeAt($secret, Totp::step())])->assertOk()->json('data.recovery_codes');
    expect($codes)->toHaveCount(10)->and(count(array_unique($codes)))->toBe(10);

    Sanctum::actingAs($admin->fresh()); // each real request loads the user afresh
    $this->getJson('/api/v1/auth/two-factor')->assertJsonPath('data.enabled', true)->assertJsonPath('data.recovery_codes_left', 10);
    // Secrets never leave in user payloads.
    expect(json_encode($admin->fresh()->toArray()))->not->toContain($secret);
});

it('asks for a code at login, then signs in with a right code only once', function () {
    $admin = User::factory()->admin()->create();
    [$secret] = tfEnable($admin);

    $res = tfLogin($admin)->assertOk()->assertJsonPath('data.two_factor_required', true)->assertJsonMissingPath('data.token');
    $challenge = $res->json('data.challenge');

    $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $challenge, 'code' => '123456'])
        ->assertUnprocessable()->assertJsonValidationErrors('code');

    // The confirm step already used the current step: the next one is the earliest that works.
    $next = Totp::codeAt($secret, Totp::step() + 1);
    $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $challenge, 'code' => $next])
        ->assertOk()->assertJsonStructure(['data' => ['token', 'user' => ['id', 'email']]]);

    // The challenge is spent, and the same code cannot be used again.
    $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $challenge, 'code' => $next])->assertUnprocessable();
    $again = tfLogin($admin)->json('data.challenge');
    $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $again, 'code' => $next])->assertUnprocessable();
});

it('accepts a recovery code once', function () {
    $admin = User::factory()->admin()->create();
    [, $codes] = tfEnable($admin);

    $c1 = tfLogin($admin)->json('data.challenge');
    $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $c1, 'recovery_code' => strtolower($codes[0])])->assertOk();

    $c2 = tfLogin($admin)->json('data.challenge');
    $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $c2, 'recovery_code' => $codes[0]])->assertUnprocessable();

    Sanctum::actingAs($admin->fresh());
    $this->getJson('/api/v1/auth/two-factor')->assertJsonPath('data.recovery_codes_left', 9);
});

it('stops a challenge after 5 wrong answers and when it expires', function () {
    $admin = User::factory()->admin()->create();
    [$secret] = tfEnable($admin);

    $c = tfLogin($admin)->json('data.challenge');
    foreach (range(1, 5) as $i) {
        $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $c, 'code' => '000000'])->assertUnprocessable();
    }
    $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $c, 'code' => Totp::codeAt($secret, Totp::step() + 1)])->assertUnprocessable();

    $c2 = tfLogin($admin)->json('data.challenge');
    $this->travel(6)->minutes();
    $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $c2, 'code' => Totp::codeAt($secret, Totp::step())])->assertUnprocessable();
});

it('locks the account after 10 wrong codes across challenges, until the window ends', function () {
    $admin = User::factory()->admin()->create();
    [$secret] = tfEnable($admin);

    // Two fresh challenges of 5 wrong answers each: 10 failures for the account.
    foreach ([1, 2] as $round) {
        $c = tfLogin($admin)->json('data.challenge');
        foreach (range(1, 5) as $i) {
            $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $c, 'code' => '000000'])->assertUnprocessable();
        }
    }
    // A third challenge: even the right code is refused now.
    $c = tfLogin($admin)->json('data.challenge');
    $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $c, 'code' => Totp::codeAt($secret, Totp::step() + 1)])
        ->assertUnprocessable()->assertJsonPath('errors.code.0', 'Too many wrong codes for this account. Wait 15 minutes, then sign in again.');

    // Laravel's travel() moves the app clock (cache expiry), not time(): the next code is still unused.
    $this->travel(16)->minutes();
    $c = tfLogin($admin)->json('data.challenge');
    $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $c, 'code' => Totp::codeAt($secret, Totp::step() + 1)])->assertOk();
});

it('replaces recovery codes and turns off only with the password', function () {
    $admin = User::factory()->admin()->create();
    [, $old] = tfEnable($admin);
    Sanctum::actingAs($admin->fresh());

    $this->postJson('/api/v1/auth/two-factor/recovery-codes', ['password' => 'nope'])->assertUnprocessable();
    $new = $this->postJson('/api/v1/auth/two-factor/recovery-codes', ['password' => 'password'])->assertOk()->json('data.recovery_codes');
    expect($new)->toHaveCount(10)->and(array_intersect($new, $old))->toBe([]);

    $this->deleteJson('/api/v1/auth/two-factor', ['password' => 'nope'])->assertUnprocessable();
    $this->deleteJson('/api/v1/auth/two-factor', ['password' => 'password'])->assertOk();
    $this->getJson('/api/v1/auth/two-factor')->assertJsonPath('data.enabled', false);

    app('auth')->forgetGuards();
    tfLogin($admin)->assertOk()->assertJsonStructure(['data' => ['token']]);
});

it('is for admins and super admins only', function () {
    Sanctum::actingAs(User::factory()->seller()->create());
    $this->getJson('/api/v1/auth/two-factor')->assertOk()->assertJsonPath('data.allowed', false);
    $this->postJson('/api/v1/auth/two-factor/setup', ['password' => 'password'])->assertForbidden();

    $super = User::factory()->superAdmin()->create();
    [$secret] = tfEnable($super);
    tfLogin($super)->assertJsonPath('data.two_factor_required', true);
});

it('can be reset by the developer command', function () {
    $admin = User::factory()->admin()->create();
    tfEnable($admin);

    $this->artisan('auth:reset-two-factor', ['email' => strtoupper($admin->email)])->assertSuccessful();
    tfLogin($admin)->assertOk()->assertJsonStructure(['data' => ['token']]);
    $this->artisan('auth:reset-two-factor', ['email' => 'nobody@example.com'])->assertFailed();
});

it('gives the code step its own rate limit, apart from login', function () {
    $this->withMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $admin = User::factory()->admin()->create();
    [$secret] = tfEnable($admin);

    // Use up most of the login budget (5 per minute per address)...
    foreach (range(1, 3) as $i) {
        $this->postJson('/api/v1/auth/login', ['login' => $admin->email, 'password' => 'wrong'])->assertUnprocessable();
    }
    $c = tfLogin($admin)->json('data.challenge');
    // ...then a few wrong codes: these count against the code step's own budget, not login's.
    foreach (range(1, 3) as $i) {
        $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $c, 'code' => '000000'])->assertUnprocessable();
    }
    $this->postJson('/api/v1/auth/two-factor/challenge', ['challenge' => $c, 'code' => Totp::codeAt($secret, Totp::step() + 1)])->assertOk();
});
