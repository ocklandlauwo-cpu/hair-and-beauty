<?php

use App\Models\Business;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

/** Login matches lower(email), so emails are stored lowercase and unique case-insensitively. */
function canonicalEmailOtherAdmin(): User
{
    $b = Business::create(['name' => 'Email Biz', 'slug' => 'email-'.uniqid(), 'owner_name' => 'Test Owner', 'industry' => 'retail',
        'trial_ends_at' => now('Africa/Dar_es_Salaam')->addDays(29)->toDateString()]);

    return BusinessContext::run($b, fn () => User::factory()->admin()->create(['business_id' => $b->id]));
}

test('emails are stored trimmed and lowercase', function () {
    $user = User::factory()->create(['email' => '  Mixed.Case@Example.COM ']);

    expect($user->fresh()->email)->toBe('mixed.case@example.com');
});

test('another business admin cannot create a case variant of an existing email', function () {
    $tag = uniqid();
    User::factory()->create(['email' => "owner{$tag}@x.com"]);

    $bAdmin = canonicalEmailOtherAdmin();
    Sanctum::actingAs($bAdmin);

    BusinessContext::run($bAdmin->business_id, fn () => $this->postJson('/api/v1/users', [
        'name' => 'Hijack', 'email' => "Owner{$tag}@X.com", 'password' => 'password123', 'role' => 'seller',
    ])->assertStatus(422)->assertJsonValidationErrors('email'));

    expect(User::withoutGlobalScopes()->whereRaw('lower(email) = ?', ["owner{$tag}@x.com"])->count())->toBe(1);
});

test('updating a user to a case variant of another user email is rejected, own email is fine', function () {
    $tag = uniqid();
    User::factory()->create(['email' => "taken{$tag}@x.com"]);
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);
    $own = User::factory()->seller()->create(['email' => "self{$tag}@x.com"]);

    $this->putJson("/api/v1/users/{$own->id}", ['email' => "TAKEN{$tag}@x.com"])
        ->assertStatus(422)->assertJsonValidationErrors('email');

    $this->putJson("/api/v1/users/{$own->id}", ['email' => "Self{$tag}@X.com"])->assertOk();
    expect($own->fresh()->email)->toBe("self{$tag}@x.com");
});

test('a raw insert of a case variant email fails on the database index', function () {
    $tag = uniqid();
    User::factory()->create(['email' => "raw{$tag}@x.com"]);

    expect(fn () => DB::transaction(fn () => DB::table('users')->insert([
        'name' => 'Raw', 'email' => "RAW{$tag}@x.com", 'password' => 'x', 'role' => 'seller', 'is_active' => true,
    ])))->toThrow(QueryException::class, 'users_email_lower_unique');
});

test('login with mixed-case email input still works', function () {
    $tag = uniqid();
    User::factory()->create(['email' => "login{$tag}@example.com", 'password' => Hash::make('password')]);

    $this->postJson('/api/v1/auth/login', ['login' => "  LoGiN{$tag}@Example.COM ", 'password' => 'password'])
        ->assertOk();
});

test('super admin command rejects a case variant email and stores lowercase', function () {
    $tag = uniqid();
    User::factory()->create(['email' => "exists{$tag}@x.com"]);

    $this->artisan('platform:create-super-admin', ['email' => "EXISTS{$tag}@X.com", 'name' => 'Dup'])
        ->assertFailed();

    $this->artisan('platform:create-super-admin', ['email' => "Root{$tag}@Platform.TEST", 'name' => 'Root'])
        ->expectsQuestion('Password', 'secret-pass-1')
        ->expectsQuestion('Confirm password', 'secret-pass-1')
        ->assertSuccessful();

    expect(User::withoutGlobalScopes()->where('email', "root{$tag}@platform.test")->value('role'))->toBe('super_admin');
});
