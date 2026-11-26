<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

it('issues a bearer token on valid credentials', function () {
    User::factory()->create([
        'email'    => 'admin@example.com',
        'password' => Hash::make('password'),
        'role'     => 'admin',
        'is_active' => true,
    ]);

    $this->postJson('/api/v1/auth/login', [
        'login'    => 'admin@example.com',
        'password' => 'password',
    ])
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'token',
                'user' => ['id', 'name', 'email', 'role', 'location_id', 'is_active'],
            ],
        ]);
});

it('returns 422 for invalid credentials', function () {
    User::factory()->create(['email' => 'user@example.com']);

    $this->postJson('/api/v1/auth/login', [
        'login'    => 'user@example.com',
        'password' => 'wrong',
    ])->assertUnprocessable();
});

it('returns 422 for inactive users', function () {
    User::factory()->inactive()->create([
        'email'    => 'inactive@example.com',
        'password' => Hash::make('password'),
    ]);

    $this->postJson('/api/v1/auth/login', [
        'login'    => 'inactive@example.com',
        'password' => 'password',
    ])->assertUnprocessable();
});

it('returns the authenticated user on GET /me', function () {
    $locationId = \Illuminate\Support\Facades\DB::table('locations')->insertGetId([
        'name' => 'Test Shop', 'type' => 'shop', 'geofence_radius_m' => 100,
        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $user = User::factory()->seller()->create(['location_id' => $locationId]);
    Sanctum::actingAs($user);

    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.id', $user->id)
        ->assertJsonPath('data.role', 'seller')
        ->assertJsonPath('data.location_id', $locationId)
        ->assertJsonPath('data.is_active', true);
});

it('returns 401 for unauthenticated GET /me', function () {
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
});

it('revokes the current token on POST /logout', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->postJson('/api/v1/auth/logout')->assertOk()
        ->assertJsonPath('message', 'Logged out successfully');

    expect($user->tokens()->count())->toBe(0);
});

it('returns 401 for unauthenticated POST /logout', function () {
    $this->postJson('/api/v1/auth/logout')->assertUnauthorized();
});

it('logs in by phone in every accepted format', function (string $input) {
    User::factory()->create(['phone' => '0754405596', 'password' => Hash::make('password')]);

    $this->postJson('/api/v1/auth/login', ['login' => $input, 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.user.phone', '255754405596');
})->with(['0754 405 596', '+255754405596', '255754405596', '0754-405-596', '0754405596']);

it('matches email case-insensitively', function () {
    User::factory()->create(['email' => 'Mixed@Example.com', 'password' => Hash::make('password')]);

    $this->postJson('/api/v1/auth/login', ['login' => 'MIXED@example.com', 'password' => 'password'])
        ->assertOk();
});

it('rejects a wrong password with a login error', function () {
    User::factory()->create(['phone' => '0754405596', 'password' => Hash::make('password')]);

    $this->postJson('/api/v1/auth/login', ['login' => '0754405596', 'password' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.login.0', 'The provided credentials are incorrect.');
});

it('refuses users of an inactive business', function () {
    $b = \App\Models\Business::create(['name' => 'Dormant', 'slug' => 'dormant', 'owner_name' => 'Test Owner', 'industry' => 'beauty', 'is_active' => false]);
    User::factory()->create(['business_id' => $b->id, 'email' => 'd@example.com', 'password' => Hash::make('password')]);

    $this->postJson('/api/v1/auth/login', ['login' => 'd@example.com', 'password' => 'password'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.login.0', 'This business account is not active.');
});

it('logs in a super admin with a null business', function () {
    User::factory()->superAdmin()->create(['email' => 'sa@example.com', 'password' => Hash::make('password')]);

    $this->postJson('/api/v1/auth/login', ['login' => 'sa@example.com', 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.user.business', null);
});

it('includes the business on login and me', function () {
    $user = User::factory()->create(['email' => 'b1@example.com', 'password' => Hash::make('password')]);

    $this->postJson('/api/v1/auth/login', ['login' => 'b1@example.com', 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.user.business.id', 1)
        ->assertJsonPath('data.user.business.name', 'Hair & Beauty Intelligence');

    Sanctum::actingAs($user);
    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.business.name', 'Hair & Beauty Intelligence');
});
