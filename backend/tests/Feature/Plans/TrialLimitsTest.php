<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\SubscriptionEntry;
use App\Support\Subscription\Entitlements;

/* SRS decision 2 (17 Dec 2026): during the trial, limits are capped at the smallest active plan of the business type. */

function tlBusiness(string $planCode, string $type = 'vehicle', bool $paid = false): Business
{
    $plan = Plan::where('code', $planCode)->firstOrFail();
    $b = Business::create([
        'name' => 'TL', 'slug' => 'tl-'.uniqid(), 'industry' => 'x', 'owner_name' => 'O', 'is_active' => true,
        'business_type' => $type, 'modules' => [], 'plan_id' => $plan->id,
        'trial_ends_at' => now()->addDays(20)->toDateString(),
    ])->refresh();
    if ($paid) {
        SubscriptionEntry::create([
            'business_id' => $b->id, 'type' => 'subscription', 'plan_id' => $plan->id, 'billing_cycle' => 'monthly',
            'period_start' => now()->subDay()->toDateString(), 'period_end' => now()->addMonth()->toDateString(),
            'amount' => 1, 'payment_method' => 'cash', 'paid_at' => now()->subDay()->toDateString(),
        ]);
    }

    return $b;
}

/** The cheapest active plan of a business type: the trial's ceiling. */
function tlSmallest(string $type): Plan
{
    return Plan::where('is_active', true)->where('business_type', $type)->orderBy('monthly_price')->orderBy('id')->firstOrFail();
}

it('caps a trial on a big vehicle plan at the smallest vehicle plan', function () {
    $small = tlSmallest('vehicle');
    $limits = Entitlements::for(tlBusiness('veh_enterprise'))->limits();

    expect($limits['vehicles']['max'])->toBe($small->max_vehicles)
        ->and($limits['users']['max'])->toBe($small->max_users);
});

it('gives a paying business its full plan', function () {
    $big = Plan::where('code', 'veh_enterprise')->firstOrFail();
    $limits = Entitlements::for(tlBusiness('veh_enterprise', paid: true))->limits();

    expect($limits['vehicles']['max'])->toBe($big->max_vehicles)
        ->and($limits['users']['max'])->toBe($big->max_users);
});

it('caps a retail trial too, never above the trial plan itself', function () {
    $small = tlSmallest('retail');
    $limits = Entitlements::for(tlBusiness('professional', 'retail'))->limits();
    expect($limits['shops']['max'])->toBe($small->max_shops)
        ->and($limits['users']['max'])->toBe($small->max_users);

    // A trial on the smallest plan itself is unchanged.
    $own = Entitlements::for(tlBusiness($small->code, 'retail'))->limits();
    expect($own['shops']['max'])->toBe($small->max_shops);
});

it('reports the trial cap in the entitlements', function () {
    $e = Entitlements::for(tlBusiness('veh_enterprise'))->toArray();
    expect($e['trial_capped_to'] ?? null)->toBe(tlSmallest('vehicle')->name);

    $paid = Entitlements::for(tlBusiness('veh_enterprise', paid: true))->toArray();
    expect($paid['trial_capped_to'] ?? null)->toBeNull();
});

it('keeps the cap for a business that never paid, in its grace days or on an extension', function () {
    $small = tlSmallest('vehicle');

    // Trial over, inside the 7 grace days.
    $grace = tlBusiness('veh_enterprise');
    $grace->update(['trial_ends_at' => now()->subDays(2)->toDateString()]);
    expect(Entitlements::for($grace->refresh())->limits()['vehicles']['max'])->toBe($small->max_vehicles);

    // Trial extended by the super admin (an extension is not a payment).
    $extended = tlBusiness('veh_enterprise');
    $extended->update(['trial_ends_at' => now()->subDays(2)->toDateString()]);
    SubscriptionEntry::create([
        'business_id' => $extended->id, 'type' => 'extension',
        'period_start' => now()->subDay()->toDateString(), 'period_end' => now()->addDays(30)->toDateString(),
        'amount' => 0, 'note' => 'More time to try',
    ]);
    expect(Entitlements::for($extended->refresh())->limits()['vehicles']['max'])->toBe($small->max_vehicles);
});

it('caps the monthly SMS allowance too until the first payment', function () {
    $small = tlSmallest('vehicle');
    $big = Plan::where('code', 'veh_enterprise')->firstOrFail();

    expect(Entitlements::for(tlBusiness('veh_enterprise'))->smsPerMonth())->toBe((int) $small->sms_per_month)
        ->and(\App\Services\Sms\SmsBalance::for(tlBusiness('veh_enterprise'))->allowance)->toBe((int) $small->sms_per_month)
        ->and(Entitlements::for(tlBusiness('veh_enterprise', paid: true))->smsPerMonth())->toBe((int) $big->sms_per_month);
});
