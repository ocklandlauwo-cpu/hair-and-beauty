<?php

use App\Models\Business;
use App\Models\Category;
use App\Models\Location;
use App\Models\News;
use App\Models\SubscriptionEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

const BAM_READ_ONLY_MESSAGE = 'Your subscription has expired. You can view and export data. Contact Biashara Kidigit to renew.';

/** Put business 1 on trial-only access ending $offsetDays from today (EAT), entries voided. Rolled back by the test transaction. */
function bamTrialEndingIn(int $offsetDays): void
{
    SubscriptionEntry::where('business_id', 1)->whereNull('voided_at')->update(['voided_at' => now()]);
    Business::whereKey(1)->update([
        'trial_ends_at' => now('Africa/Dar_es_Salaam')->addDays($offsetDays)->toDateString(),
    ]);
}

it('read-only business can read and log out but not write', function () {
    bamTrialEndingIn(-8);
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->getJson('/api/v1/products')->assertOk();
    $this->postJson('/api/v1/categories', ['name' => 'RO Cat '.uniqid()])
        ->assertForbidden()
        ->assertExactJson(['code' => 'subscription_read_only', 'message' => BAM_READ_ONLY_MESSAGE]);
    $this->postJson('/api/v1/auth/logout')->assertOk();
});

it('read-only blocks PUT, PATCH and DELETE too', function () {
    $admin = User::factory()->admin()->create();
    $cat = Category::create(['name' => 'RO Put '.uniqid()]);
    $news = News::create(['title' => 'RO News', 'body' => 'b', 'created_by' => $admin->id, 'is_published' => false]);
    $locationId = Location::query()->value('id');
    bamTrialEndingIn(-8);
    Sanctum::actingAs($admin);

    $this->putJson("/api/v1/categories/{$cat->id}", ['name' => 'x'])->assertForbidden()->assertJsonPath('code', 'subscription_read_only');
    $this->patchJson("/api/v1/locations/{$locationId}", [])->assertForbidden()->assertJsonPath('code', 'subscription_read_only');
    $this->deleteJson("/api/v1/news/{$news->id}")->assertForbidden()->assertJsonPath('code', 'subscription_read_only');
    expect(News::whereKey($news->id)->exists())->toBeTrue();
});

it('grace business can still write', function () {
    bamTrialEndingIn(-3);
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->postJson('/api/v1/categories', ['name' => 'Grace Cat '.uniqid()])->assertCreated();
});

it('a token issued before the business was switched off stops working on the next request', function () {
    $user = User::factory()->admin()->create();
    $token = $user->createToken('api')->plainTextToken;
    $headers = ['Authorization' => 'Bearer '.$token];

    $this->getJson('/api/v1/products', $headers)->assertOk();

    Business::whereKey(1)->update(['is_active' => false]);

    $this->getJson('/api/v1/products', $headers)
        ->assertForbidden()
        ->assertExactJson(['code' => 'business_inactive', 'message' => 'This business account is not active.']);

    // Hardening: the token is revoked on the server, not only dropped by the browser.
    expect($user->tokens()->count())->toBe(0);
    app('auth')->forgetGuards();
    $this->postJson('/api/v1/categories', ['name' => 'Off '.uniqid()], $headers)->assertUnauthorized();
});

it('keeps a log-in-as token on an inactive business for the browser to end', function () {
    $user = User::factory()->admin()->create();
    $token = $user->createToken(\App\Http\Controllers\Api\V1\Platform\ImpersonationController::TOKEN_NAME, ['*'], now()->addHour())->plainTextToken;
    Business::whereKey(1)->update(['is_active' => false]);

    $this->getJson('/api/v1/products', ['Authorization' => 'Bearer '.$token])->assertForbidden()->assertJsonPath('code', 'business_inactive');
    expect($user->tokens()->count())->toBe(1);
});

it('computes the access status with a single subscription query per request', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    DB::enableQueryLog();
    $this->getJson('/api/v1/categories')->assertOk();
    $entryQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'subscription_entries'));
    DB::disableQueryLog();

    expect($entryQueries)->toHaveCount(1);
});

it('/auth/me includes the business access status', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.business.access.status', 'active')
        ->assertJsonPath('data.business.access.ends_at', '2027-11-25')
        ->assertJsonPath('data.business.access.grace_ends_at', '2027-12-02')
        ->assertJsonStructure(['data' => ['business' => ['id', 'name', 'access' => ['status', 'ends_at', 'grace_ends_at', 'days_left']]]]);
});

it('/auth/me reports read_only for a read-only business', function () {
    bamTrialEndingIn(-8);
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.business.access.status', 'read_only');
});

it('login response includes the business access status', function () {
    User::factory()->admin()->create(['email' => 'bam-login@example.com', 'password' => Hash::make('password')]);

    $this->postJson('/api/v1/auth/login', ['login' => 'bam-login@example.com', 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.user.business.access.status', 'active');
});

it('super admin is unaffected', function () {
    Sanctum::actingAs(User::factory()->superAdmin()->create());

    $this->getJson('/api/v1/platform/businesses')->assertOk();
    $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.business', null);
});
