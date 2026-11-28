<?php

use App\Models\Business;
use App\Models\Location;
use App\Models\Plan;
use App\Models\SubscriptionEntry;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

function bssEntry(int $businessId, array $over = []): SubscriptionEntry
{
    return SubscriptionEntry::create($over + [
        'business_id' => $businessId,
        'type' => 'subscription',
        'plan_id' => Plan::where('code', 'professional')->value('id'),
        'billing_cycle' => 'annual',
        'period_start' => '2026-11-26',
        'period_end' => '2027-11-25',
        'amount' => 862500,
        'payment_method' => 'cash',
        'payment_reference' => 'SECRET-REF',
        'paid_at' => '2026-11-26',
        'note' => 'n',
    ]);
}

it('an admin sees only their own business entries without payment references', function () {
    $other = Business::create(['name' => 'Other', 'slug' => 'other-'.uniqid(), 'owner_name' => 'O', 'industry' => 'retail', 'trial_ends_at' => now()->addDays(29)->toDateString()]);
    bssEntry($other->id, ['note' => 'OTHER-BIZ-ENTRY', 'amount' => 111]);
    bssEntry(1, ['note' => 'voided one', 'voided_at' => now()]);
    Sanctum::actingAs(User::factory()->admin()->create());

    $res = $this->getJson('/api/v1/business/subscription')->assertOk();

    $res->assertJsonPath('plan.code', 'professional')
        ->assertJsonStructure(['plan' => ['code', 'name', 'max_shops', 'max_users', 'max_products', 'sms_per_month'], 'access', 'entries']);
    $json = $res->getContent();
    expect($json)->not->toContain('OTHER-BIZ-ENTRY')->not->toContain('SECRET-REF')->not->toContain('voided one')->not->toContain('payment_reference');
    $entries = $res->json('entries');
    expect($entries)->not->toBeEmpty();
    expect(array_keys($entries[0]))->toEqualCanonicalizing(['type', 'plan_name', 'billing_cycle', 'addon_type', 'addon_quantity', 'period_start', 'period_end', 'amount', 'paid_at', 'note']);
});

it('a seller cannot view the subscription', function () {
    Sanctum::actingAs(User::factory()->seller()->create());
    $this->getJson('/api/v1/business/subscription')->assertForbidden();
});

it('an admin adds a shop that appears in the locations list', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->postJson('/api/v1/locations', ['name' => 'New Shop X', 'type' => 'store'])
        ->assertCreated()->assertJsonPath('data.name', 'New Shop X')->assertJsonPath('data.type', 'shop');

    expect(collect($this->getJson('/api/v1/locations')->json('data'))->pluck('name'))->toContain('New Shop X');
    expect(Location::where('name', 'New Shop X')->value('business_id'))->toBe(1);
});

it('validates the shop name', function () {
    Sanctum::actingAs(User::factory()->admin()->create());
    $this->postJson('/api/v1/locations', [])->assertUnprocessable();
    $this->postJson('/api/v1/locations', ['name' => str_repeat('a', 101)])->assertUnprocessable();
});

it('a seller cannot add a shop', function () {
    Sanctum::actingAs(User::factory()->seller()->create());
    $this->postJson('/api/v1/locations', ['name' => 'Nope'])->assertForbidden();
    expect(Location::where('name', 'Nope')->exists())->toBeFalse();
});

it('a read-only business cannot add a shop', function () {
    SubscriptionEntry::where('business_id', 1)->whereNull('voided_at')->update(['voided_at' => now()]);
    Business::whereKey(1)->update(['trial_ends_at' => now('Africa/Dar_es_Salaam')->subDays(8)->toDateString()]);
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->postJson('/api/v1/locations', ['name' => 'RO Shop'])
        ->assertForbidden()->assertJsonPath('code', 'subscription_read_only');
});

it('orders entries by period start, newest first, with unpaid extensions not floating to the top', function () {
    bssEntry(1, ['type' => 'extension', 'plan_id' => null, 'billing_cycle' => null, 'amount' => 0, 'paid_at' => null, 'period_start' => '2020-01-01', 'period_end' => '2020-02-01', 'note' => 'OLD-EXT']);
    bssEntry(1, ['period_start' => '2028-01-01', 'period_end' => '2028-12-31', 'note' => 'NEW-PAID']);
    Sanctum::actingAs(User::factory()->admin()->create());

    $notes = collect($this->getJson('/api/v1/business/subscription')->json('entries'))->pluck('note')->all();
    expect(array_search('NEW-PAID', $notes))->toBeLessThan(array_search('OLD-EXT', $notes));
});

it('a super admin gets 403 on both business-side endpoints', function () {
    Sanctum::actingAs(User::factory()->superAdmin()->create());
    $this->getJson('/api/v1/business/subscription')->assertForbidden();
    $this->postJson('/api/v1/locations', ['name' => 'SA Shop'])->assertForbidden();
});
