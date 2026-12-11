<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use App\Services\BusinessLogo;
use App\Services\Platform\CreateBusiness;
use App\Support\BusinessContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * Project 4, Task 6: the public business endpoint and the branded login (business_slug).
 * Review Focus 4: a slugged login refusal must be indistinguishable from a wrong password.
 */

/** A business made by the wizard, and its first admin (password secret-pass-1). */
function blBusiness(string $name = 'Brand Biz'): array
{
    $u = uniqid();
    $business = app(CreateBusiness::class)->handle([
        'name' => "{$name} {$u}", 'industry' => 'retail', 'contact_phone' => '0754 000 444', 'owner_name' => 'Owner',
        'contact_email' => "owner-{$u}@example.com",
        'plan_id' => Plan::where('code', 'professional')->value('id'), 'start' => 'trial',
        'admin' => ['name' => 'BL Admin', 'email' => "bl-admin-{$u}@example.com", 'password' => 'secret-pass-1'],
        'business_type' => 'retail', 'store_name' => 'Main Store', 'shops' => ['Shop A'],
    ], null);

    return [$business->fresh(), User::withoutGlobalScopes()->where('business_id', $business->id)->sole()];
}

/** A login as a fresh guest request (no guard state, no business context). */
function blLogin(array $body): TestResponse
{
    Auth::forgetGuards();
    BusinessContext::set(null);
    $response = test()->postJson('/api/v1/auth/login', $body);
    BusinessContext::set(1);

    return $response;
}

function blPublic(string $slug): TestResponse
{
    BusinessContext::set(null);
    $response = test()->getJson('/api/v1/public/businesses/'.rawurlencode($slug));
    BusinessContext::set(1);

    return $response;
}

beforeEach(function () {
    Cache::flush(); // throttle counters
    Storage::fake('public');
});

// ── Public endpoint ────────────────────────────────────────────────────────

it('shows only the name and logo of an active business', function () {
    [$business] = blBusiness();

    $plain = blPublic($business->slug)->assertOk();
    expect($plain->json())->toBe(['data' => ['name' => $business->name, 'logo_url' => null]]);

    DB::update("UPDATE businesses SET settings = settings || '{\"display_name\": \"Zuri Salon\"}'::jsonb WHERE id = ?", [$business->id]);
    app(BusinessLogo::class)->store($business, UploadedFile::fake()->image('logo.png', 20, 20));

    $json = blPublic($business->slug)->assertOk()->json();
    expect(array_keys($json))->toBe(['data'])
        ->and(array_keys($json['data']))->toBe(['name', 'logo_url'])
        ->and($json['data']['name'])->toBe('Zuri Salon')
        ->and($json['data']['logo_url'])->toBe(Storage::disk('public')->url($business->fresh()->logoPath()));

    // Nothing else about the business leaks into the body.
    $body = blPublic($business->slug)->getContent();
    foreach ([(string) $business->id, $business->slug, $business->contact_phone, $business->contact_email, $business->owner_name] as $secret) {
        expect(str_contains($body, '"'.$secret.'"'))->toBeFalse("leaked {$secret}");
    }
});

it('still shows a read-only business login', function () {
    [$business] = blBusiness();
    Business::whereKey($business->id)->update(['trial_ends_at' => now('Africa/Dar_es_Salaam')->subDays(30)->toDateString()]);

    blPublic($business->slug)->assertOk()->assertJsonPath('data.name', $business->name);
});

it('answers an inactive business exactly like an unknown slug', function () {
    [$business] = blBusiness();
    Business::whereKey($business->id)->update(['is_active' => false]);

    $inactive = blPublic($business->slug)->assertNotFound();
    $unknown = blPublic('no-such-business-'.uniqid())->assertNotFound();
    $long = blPublic(str_repeat('a', 150))->assertNotFound();

    expect($inactive->json())->toBe($unknown->json())
        ->and($long->json())->toBe($unknown->json())
        ->and($unknown->json())->toBe(['message' => 'Business not found.']);
});

it('rate-limits the public endpoint', function () {
    for ($i = 0; $i < 30; $i++) {
        blPublic('unknown-slug');
    }
    blPublic('unknown-slug')->assertStatus(429);
});

// ── Branded login ──────────────────────────────────────────────────────────

it('signs in a business user on their own branded login', function () {
    [$business, $admin] = blBusiness();

    blLogin(['login' => $admin->email, 'password' => 'secret-pass-1', 'business_slug' => $business->slug])
        ->assertOk()
        ->assertJsonPath('data.user.id', $admin->id)
        ->assertJsonPath('data.user.business.display_name', $business->name);
});

it('refuses another business user exactly like a wrong password', function () {
    [$business, $admin] = blBusiness();
    [, $other] = blBusiness('Other Biz');

    $wrongPassword = blLogin(['login' => $admin->email, 'password' => 'wrong-pass', 'business_slug' => $business->slug])->assertStatus(422);
    $otherBusiness = blLogin(['login' => $other->email, 'password' => 'secret-pass-1', 'business_slug' => $business->slug]);
    $unknownUser = blLogin(['login' => 'nobody-'.uniqid().'@example.com', 'password' => 'secret-pass-1', 'business_slug' => $business->slug]);

    expect($otherBusiness->status())->toBe($wrongPassword->status())
        ->and($otherBusiness->json())->toBe($wrongPassword->json())
        ->and($unknownUser->status())->toBe($wrongPassword->status())
        ->and($unknownUser->json())->toBe($wrongPassword->json())
        ->and($wrongPassword->json())->toBe([
            'message' => 'The provided credentials are incorrect.',
            'errors' => ['login' => ['The provided credentials are incorrect.']],
        ])
        ->and($other->tokens()->count())->toBe(0);
});

it('refuses by phone too, and an inactive user of another business gets the same answer', function () {
    [$business, $admin] = blBusiness();
    [, $other] = blBusiness('Other Biz');
    User::withoutGlobalScopes()->whereKey($other->id)->update(['phone' => '255754123987', 'is_active' => false]);

    $wrongPassword = blLogin(['login' => $admin->email, 'password' => 'wrong-pass', 'business_slug' => $business->slug]);
    $byPhone = blLogin(['login' => '0754 123 987', 'password' => 'secret-pass-1', 'business_slug' => $business->slug]);

    expect($byPhone->status())->toBe(422)
        ->and($byPhone->json())->toBe($wrongPassword->json());
});

it('refuses a super admin and an unknown or inactive business slug with the same answer', function () {
    [$business, $admin] = blBusiness();
    $super = User::factory()->superAdmin()->create(['password' => bcrypt('secret-pass-1')]);

    $wrongPassword = blLogin(['login' => $admin->email, 'password' => 'wrong-pass', 'business_slug' => $business->slug]);
    $asSuper = blLogin(['login' => $super->email, 'password' => 'secret-pass-1', 'business_slug' => $business->slug]);
    $unknownSlug = blLogin(['login' => $admin->email, 'password' => 'secret-pass-1', 'business_slug' => 'no-such-'.uniqid()]);

    Business::whereKey($business->id)->update(['is_active' => false]);
    $inactive = blLogin(['login' => $admin->email, 'password' => 'secret-pass-1', 'business_slug' => $business->slug]);

    foreach ([$asSuper, $unknownSlug, $inactive] as $response) {
        expect($response->status())->toBe($wrongPassword->status())
            ->and($response->json())->toBe($wrongPassword->json());
    }
});

it('leaves the general login unchanged', function () {
    [$business, $admin] = blBusiness();
    $super = User::factory()->superAdmin()->create(['password' => bcrypt('secret-pass-1')]);

    blLogin(['login' => $admin->email, 'password' => 'secret-pass-1'])->assertOk()->assertJsonPath('data.user.id', $admin->id);
    blLogin(['login' => $super->email, 'password' => 'secret-pass-1'])->assertOk()->assertJsonPath('data.user.business', null);
    blLogin(['login' => $admin->email, 'password' => 'secret-pass-1', 'business_slug' => ''])->assertOk();

    Business::whereKey($business->id)->update(['is_active' => false]);
    blLogin(['login' => $admin->email, 'password' => 'secret-pass-1'])
        ->assertStatus(422)
        ->assertJsonPath('errors.login.0', 'This business account is not active.');
});

it('validates business_slug', function () {
    [, $admin] = blBusiness();

    blLogin(['login' => $admin->email, 'password' => 'secret-pass-1', 'business_slug' => str_repeat('a', 101)])
        ->assertStatus(422)->assertJsonValidationErrors('business_slug');
    blLogin(['login' => $admin->email, 'password' => 'secret-pass-1', 'business_slug' => ['x']])
        ->assertStatus(422)->assertJsonValidationErrors('business_slug');
});
