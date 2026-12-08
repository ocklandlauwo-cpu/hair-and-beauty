<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

it('gives Hair & Beauty every module', function () {
    expect(Business::findOrFail(1)->modules)->toEqualCanonicalizing(array_values(array_diff(Business::MODULES, ['measured_products'])))
        ->and(Business::MODULES)->toBe(['customers', 'saloon_center', 'attendance', 'distribution', 'expiry_tracking', 'wholesale_tier', 'measured_products']);
});

it('gives the professional plan the two new features', function () {
    $features = Plan::where('code', 'professional')->firstOrFail()->features;

    expect($features)->toContain('ai_reports', 'asked_products')
        ->and(Plan::FEATURES)->toContain('ai_reports', 'asked_products');
});

it('defaults a new business to no modules and empty settings', function () {
    $b = Business::create(['name' => 'Mod Biz', 'slug' => 'mod-biz-'.uniqid(), 'industry' => 'retail',
        'contact_phone' => '0754 000 444', 'owner_name' => 'O', 'is_active' => true])->refresh();

    expect($b->modules)->toBe([])->and($b->settings)->toBe([]);
});

it('accepts the new feature keys when updating a plan', function () {
    Auth::forgetGuards();
    $headers = ['Authorization' => 'Bearer '.User::factory()->superAdmin()->create()->createToken('t')->plainTextToken];
    $plan = Plan::where('code', 'starter')->firstOrFail();

    $this->putJson('/api/v1/platform/plans/'.$plan->id, [
        'name' => $plan->name, 'monthly_price' => 25000, 'annual_price' => 287500, 'max_shops' => 1,
        'max_users' => 3, 'max_products' => 2000, 'sms_per_month' => 0,
        'features' => ['ai_reports', 'asked_products'], 'is_active' => true,
    ], $headers)->assertOk();

    expect($plan->fresh()->features)->toBe(['ai_reports', 'asked_products']);
});
