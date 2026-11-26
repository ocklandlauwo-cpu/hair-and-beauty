<?php

use App\Models\Business;
use App\Models\User;
use App\Support\BusinessContext;
use Laravel\Sanctum\Sanctum;

function scopingOtherBusiness(): Business
{
    return Business::create(['name' => 'Other Biz', 'slug' => 'other-'.uniqid(), 'owner_name' => 'Test Owner', 'industry' => 'retail']);
}

function scopingActAsAdmin1(): User
{
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);
    BusinessContext::set(1);

    return $admin;
}

test('admin lists only own business users', function () {
    $b = scopingOtherBusiness();
    $bAdmin = User::factory()->admin()->create(['business_id' => $b->id]);
    scopingActAsAdmin1();

    $emails = collect($this->getJson('/api/v1/users')->assertOk()->json('data'))->pluck('email');

    expect($emails)->not->toContain($bAdmin->email);
});

test('admin cannot update another business user', function () {
    $b = scopingOtherBusiness();
    $bAdmin = User::factory()->admin()->create(['business_id' => $b->id]);
    scopingActAsAdmin1();

    $this->putJson("/api/v1/users/{$bAdmin->id}", ['name' => 'Hacked'])->assertNotFound();
    expect(User::withoutGlobalScopes()->find($bAdmin->id)->name)->not->toBe('Hacked');
});

test('created user joins creator business', function () {
    scopingActAsAdmin1();

    $id = $this->postJson('/api/v1/users', [
        'name' => 'New', 'email' => 'new-'.uniqid().'@t.com', 'password' => 'password123', 'role' => 'seller',
    ])->assertCreated()->json('data.id');

    expect((int) User::withoutGlobalScopes()->find($id)->business_id)->toBe(1);
});

test('admin cannot update a super admin', function () {
    $super = User::factory()->superAdmin()->create();
    $name = $super->name;
    scopingActAsAdmin1();

    expect($this->putJson("/api/v1/users/{$super->id}", ['name' => 'Hacked'])->status())->toBeIn([403, 404]);
    expect(User::withoutGlobalScopes()->find($super->id)->name)->toBe($name);
});

test('policy denies cross-business and super admin targets even without scope', function () {
    $b = scopingOtherBusiness();
    $bAdmin = User::factory()->admin()->create(['business_id' => $b->id]);
    $super = User::factory()->superAdmin()->create();
    $admin = User::factory()->admin()->create();

    expect($admin->can('update', $bAdmin))->toBeFalse()
        ->and($admin->can('update', $super))->toBeFalse()
        ->and($admin->can('update', User::factory()->create()))->toBeTrue()
        ->and(User::factory()->seller()->create()->can('update', $admin))->toBeFalse();
});

test('duplicate phone across businesses in any format is rejected with 422', function () {
    $b = scopingOtherBusiness();
    User::factory()->create(['business_id' => $b->id, 'phone' => '0754405596']);
    scopingActAsAdmin1();

    $this->postJson('/api/v1/users', [
        'name' => 'Dup', 'email' => 'dup-'.uniqid().'@t.com', 'password' => 'password123',
        'role' => 'seller', 'phone' => '+255754405596',
    ])->assertStatus(422)->assertJsonValidationErrors('phone');
});

test('update with own phone is allowed, with another users phone is 422', function () {
    $b = scopingOtherBusiness();
    User::factory()->create(['business_id' => $b->id, 'phone' => '0754405596']);
    scopingActAsAdmin1();
    $mine = User::factory()->create(['phone' => '0712345678']);

    $this->putJson("/api/v1/users/{$mine->id}", ['phone' => '+255 712 345 678'])->assertOk();
    $this->putJson("/api/v1/users/{$mine->id}", ['phone' => '0754-405-596'])
        ->assertStatus(422)->assertJsonValidationErrors('phone');
});

test('scope is a no-op without business context', function () {
    $b = scopingOtherBusiness();
    $bAdmin = User::factory()->admin()->create(['business_id' => $b->id]);
    BusinessContext::clear();

    expect(User::find($bAdmin->id))->not->toBeNull();
    BusinessContext::set(1);
});
