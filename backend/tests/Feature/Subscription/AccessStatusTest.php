<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\SubscriptionEntry;
use App\Support\Subscription\AccessStatus;
use Carbon\Carbon;

const ACCESS_TZ = 'Africa/Dar_es_Salaam';

function accessDay(string $d): Carbon
{
    return Carbon::parse($d, ACCESS_TZ)->startOfDay();
}

/** In-memory business (no DB) with entries given as [type, end, ?voided]. */
function accessBiz(?string $trialEnd, array $entries = [], bool $active = true): Business
{
    $b = new Business(['is_active' => $active, 'trial_ends_at' => $trialEnd]);
    $b->setRelation('subscriptionEntries', collect(array_map(
        fn ($e) => new SubscriptionEntry([
            'type' => $e[0],
            'period_start' => '2026-01-01',
            'period_end' => $e[1],
            'voided_at' => $e[2] ?? null,
        ]),
        $entries
    )));

    return $b;
}

function accessStatusOn(Business $b, string $today): string
{
    return AccessStatus::for($b, accessDay($today))->status;
}

it('trial boundaries', function () {
    $b = accessBiz('2026-12-30');
    expect(accessStatusOn($b, '2026-12-30'))->toBe('trial')
        ->and(accessStatusOn($b, '2026-12-31'))->toBe('grace')
        ->and(accessStatusOn($b, '2027-01-06'))->toBe('grace')
        ->and(accessStatusOn($b, '2027-01-07'))->toBe('read_only');
});

it('paid annual boundaries', function () {
    $b = accessBiz(null, [['subscription', '2027-11-25']]);
    expect(accessStatusOn($b, '2027-11-25'))->toBe('active')
        ->and(accessStatusOn($b, '2027-11-26'))->toBe('grace')
        ->and(accessStatusOn($b, '2027-12-02'))->toBe('grace')
        ->and(accessStatusOn($b, '2027-12-03'))->toBe('read_only');
});

it('paid entry makes a trial business active not trial', function () {
    $b = accessBiz('2026-12-30', [['subscription', '2027-12-30']]);
    expect(accessStatusOn($b, '2026-12-01'))->toBe('active');
});

it('stacked entries end at the later one', function () {
    $b = accessBiz(null, [['subscription', '2027-11-25'], ['subscription', '2028-11-25']]);
    expect(AccessStatus::endsAt($b)->toDateString())->toBe('2028-11-25');
});

it('extension after expiry restores active', function () {
    $b = accessBiz(null, [['subscription', '2026-11-25'], ['extension', '2026-12-31']]);
    expect(accessStatusOn($b, '2026-12-05'))->toBe('active');
});

it('extension alone does not count as a paid subscription for trial', function () {
    $b = accessBiz('2026-12-30', [['extension', '2027-01-10']]);
    expect(accessStatusOn($b, '2026-12-20'))->toBe('trial');
});

it('voided entries are ignored', function () {
    $b = accessBiz(null, [['subscription', '2027-11-25', '2026-12-01 10:00:00']]);
    expect(accessStatusOn($b, '2026-12-01'))->toBe('read_only')
        ->and(AccessStatus::endsAt($b))->toBeNull();
});

it('voided paid entry returns a trial business to trial', function () {
    $b = accessBiz('2026-12-30', [['subscription', '2027-11-25', '2026-12-01 10:00:00']]);
    expect(accessStatusOn($b, '2026-12-10'))->toBe('trial');
});

it('add-ons do not move endsAt', function () {
    $b = accessBiz(null, [['subscription', '2027-11-25'], ['addon', '2030-01-01']]);
    expect(AccessStatus::endsAt($b)->toDateString())->toBe('2027-11-25');
});

it('inactive overrides everything', function () {
    $b = accessBiz('2027-12-30', [['subscription', '2027-11-25']], false);
    $s = AccessStatus::for($b, accessDay('2026-12-01'));
    expect($s->status)->toBe('inactive')->and($s->isWritable())->toBeFalse();
});

it('no trial and no entries is read_only', function () {
    $s = AccessStatus::for(accessBiz(null), accessDay('2026-12-01'));
    expect($s->status)->toBe('read_only')
        ->and($s->endsAt)->toBeNull()->and($s->graceEndsAt)->toBeNull()->and($s->daysLeft)->toBeNull()
        ->and($s->isWritable())->toBeFalse();
});

it('daysLeft is 0 on the last active day, negative after', function () {
    $b = accessBiz(null, [['subscription', '2027-11-25']]);
    expect(AccessStatus::for($b, accessDay('2027-11-25'))->daysLeft)->toBe(0)
        ->and(AccessStatus::for($b, accessDay('2027-11-24'))->daysLeft)->toBe(1)
        ->and(AccessStatus::for($b, accessDay('2027-11-27'))->daysLeft)->toBe(-2);
});

it('exposes grace end and array shape; writable in trial/active/grace', function () {
    $b = accessBiz(null, [['subscription', '2027-11-25']]);
    $s = AccessStatus::for($b, accessDay('2027-11-26'));
    expect($s->graceEndsAt->toDateString())->toBe('2027-12-02')
        ->and($s->isWritable())->toBeTrue()
        ->and($s->toArray())->toBe([
            'status' => 'grace', 'ends_at' => '2027-11-25', 'grace_ends_at' => '2027-12-02', 'days_left' => -1,
        ]);
});

it('queries the database when the relation is not loaded', function () {
    $b = Business::create(['name' => 'AS Test', 'slug' => 'as-test-'.uniqid(), 'owner_name' => 'Test Owner', 'industry' => 'hair_beauty', 'is_active' => true]);
    SubscriptionEntry::create(['business_id' => $b->id, 'type' => 'subscription', 'plan_id' => Plan::query()->value('id'), 'billing_cycle' => 'annual', 'period_start' => '2026-11-26', 'period_end' => '2027-11-25', 'amount' => 1000, 'payment_method' => 'cash']);
    SubscriptionEntry::create(['business_id' => $b->id, 'type' => 'subscription', 'plan_id' => Plan::query()->value('id'), 'billing_cycle' => 'annual', 'period_start' => '2028-01-01', 'period_end' => '2029-01-01', 'amount' => 1000, 'payment_method' => 'cash', 'voided_at' => now()]);
    $fresh = Business::find($b->id);
    expect($fresh->relationLoaded('subscriptionEntries'))->toBeFalse()
        ->and(AccessStatus::endsAt($fresh)->toDateString())->toBe('2027-11-25')
        ->and(AccessStatus::for($fresh, accessDay('2027-11-25'))->status)->toBe('active');
});

it('converts a UTC "today" to the Dar es Salaam calendar date', function () {
    $b = accessBiz(null, [['subscription', '2027-01-01']]);
    // 2026-12-31 22:30 UTC = 2027-01-01 01:30 EAT -> last active day
    $s = AccessStatus::for($b, Carbon::parse('2026-12-31 22:30:00', 'UTC'));
    expect($s->status)->toBe('active')->and($s->daysLeft)->toBe(0);
    $s = AccessStatus::for($b, Carbon::parse('2027-01-01 22:30:00', 'UTC')); // 2027-01-02 EAT
    expect($s->status)->toBe('grace')->and($s->daysLeft)->toBe(-1);
});

it('uses exactly one query on the unloaded path', function () {
    $b = Business::create(['name' => 'AS Q', 'slug' => 'as-q-'.uniqid(), 'owner_name' => 'Test Owner', 'industry' => 'hair_beauty', 'is_active' => true]);
    $fresh = Business::find($b->id);
    \Illuminate\Support\Facades\DB::enableQueryLog();
    \Illuminate\Support\Facades\DB::flushQueryLog();
    AccessStatus::for($fresh, accessDay('2026-12-01'));
    $n = count(\Illuminate\Support\Facades\DB::getQueryLog());
    \Illuminate\Support\Facades\DB::disableQueryLog();
    expect($n)->toBe(1);
});
