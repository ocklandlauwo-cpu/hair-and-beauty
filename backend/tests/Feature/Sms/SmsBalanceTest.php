<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\SubscriptionEntry;
use App\Services\Sms\SmsBalance;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function smsbAt(string $local): Carbon
{
    return Carbon::parse($local, 'Africa/Dar_es_Salaam');
}

function smsbBusiness(string $planCode = 'business', array $over = []): Business
{
    return paidThroughTrialEnd(Business::create($over + [
        'name' => 'Smsb Biz', 'slug' => 'smsb-'.uniqid(), 'industry' => 'retail', 'owner_name' => 'O',
        'is_active' => true, 'plan_id' => Plan::where('code', $planCode)->value('id'),
        'trial_ends_at' => '2027-06-30',
    ])->refresh());
}

function smsbTopup(Business $b, int $qty, string $start, string $end, array $over = []): SubscriptionEntry
{
    return SubscriptionEntry::create($over + [
        'business_id' => $b->id, 'type' => 'addon', 'addon_type' => 'sms', 'addon_quantity' => $qty,
        'period_start' => $start, 'period_end' => $end, 'amount' => 1000, 'payment_method' => 'cash',
    ]);
}

/** One sent message of $segments charged to the allowance (or to $entry), created at $at (local time). */
function smsbUsed(Business $b, int $segments, Carbon $at, ?SubscriptionEntry $entry = null): void
{
    BusinessContext::run($b, function () use ($segments, $at, $entry) {
        $utc = $at->copy()->setTimezone(config('app.timezone'));
        $id = DB::table('sms_messages')->insertGetId([
            'kind' => 'customer', 'phone' => '255758997097', 'message' => 'x', 'segments' => $segments,
            'status' => 'sent', 'attempts' => 1, 'created_at' => $utc, 'updated_at' => $utc,
        ]);
        DB::table('sms_charges')->insert([
            'sms_message_id' => $id, 'source' => $entry ? 'addon' : 'allowance',
            'subscription_entry_id' => $entry?->id, 'segments' => $segments, 'created_at' => $utc,
        ]);
    });
}

beforeEach(function () {
    config([
        'services.beem.url' => 'https://beem.test/v1/send',
        'services.beem.key' => 'k', 'services.beem.secret' => 's', 'services.beem.sender' => 'TEST',
    ]);
    Http::preventStrayRequests();
    Carbon::setTestNow(smsbAt('2026-12-15 10:00'));
});

afterEach(fn () => Carbon::setTestNow());

it('gives the Business plan 40 a month with nothing used', function () {
    $bal = SmsBalance::for(smsbBusiness());

    expect($bal->allowance)->toBe(40)
        ->and($bal->allowanceUsed)->toBe(0)
        ->and($bal->topups)->toBe([])
        ->and($bal->left)->toBe(40)
        ->and($bal->enabled)->toBeTrue();
});

it('adds active top-ups to what is left of the allowance', function () {
    $b = smsbBusiness();
    smsbUsed($b, 35, smsbAt('2026-12-03 09:00'));
    $e = smsbTopup($b, 100, '2026-12-01', '2027-02-28');

    $bal = SmsBalance::for($b);

    expect($bal->allowanceUsed)->toBe(35)
        ->and($bal->left)->toBe(105)
        ->and($bal->topups)->toBe([
            ['entry_id' => $e->id, 'quantity' => 100, 'used' => 0, 'left' => 100, 'period_end' => '2027-02-28'],
        ])
        ->and($bal->toArray())->toMatchArray(['allowance' => 40, 'allowance_used' => 35, 'left' => 105, 'enabled' => true]);
});

it('counts only this calendar month in Dar es Salaam', function () {
    Carbon::setTestNow(smsbAt('2026-12-01 08:00'));
    $b = smsbBusiness();
    smsbUsed($b, 7, smsbAt('2026-11-30 23:30'));   // last month (20:30 UTC on Nov 30)
    smsbUsed($b, 3, smsbAt('2026-12-01 00:30'));   // this month, though still Nov 30 in UTC

    $bal = SmsBalance::for($b);

    expect($bal->allowanceUsed)->toBe(3)->and($bal->left)->toBe(37);
});

it('ignores a top-up whose period has ended or not started', function () {
    $b = smsbBusiness();
    smsbTopup($b, 50, '2026-11-01', '2026-12-14');
    smsbTopup($b, 50, '2026-12-16', '2027-01-15');

    $bal = SmsBalance::for($b);

    expect($bal->topups)->toBe([])->and($bal->left)->toBe(40);
});

it('orders top-ups by oldest period end and subtracts their use', function () {
    $b = smsbBusiness();
    $late = smsbTopup($b, 5, '2026-12-01', '2027-01-31');
    $early = smsbTopup($b, 5, '2026-12-01', '2026-12-31');
    smsbUsed($b, 2, smsbAt('2026-11-20 09:00'), $early); // top-up use from last month still counts

    $bal = SmsBalance::for($b);

    expect(array_column($bal->topups, 'entry_id'))->toBe([$early->id, $late->id])
        ->and($bal->topups[0])->toMatchArray(['used' => 2, 'left' => 3])
        ->and($bal->left)->toBe(40 + 3 + 5);
});

it('drops the unused part of a voided top-up but keeps what was used', function () {
    $b = smsbBusiness();
    $e = smsbTopup($b, 100, '2026-12-01', '2027-02-28');
    smsbUsed($b, 30, smsbAt('2026-12-05 09:00'), $e);
    $e->update(['voided_at' => now(), 'void_reason' => 'mistake']);

    $bal = SmsBalance::for($b);

    expect($bal->topups)->toBe([])
        ->and($bal->left)->toBe(40)
        ->and(BusinessContext::run($b, fn () => (int) DB::table('sms_charges')->where('subscription_entry_id', $e->id)->sum('segments')))->toBe(30);
});

it('never uses another business\'s top-up', function () {
    $b = smsbBusiness();
    smsbTopup(smsbBusiness(), 100, '2026-12-01', '2027-02-28');

    expect(SmsBalance::for($b)->left)->toBe(40);
});

it('uses the plan at the time of asking after a mid-month upgrade', function () {
    $b = smsbBusiness();
    smsbUsed($b, 35, smsbAt('2026-12-03 09:00'));
    expect(SmsBalance::for($b)->left)->toBe(5);

    $b->update(['plan_id' => Plan::where('code', 'professional')->value('id')]);

    $bal = SmsBalance::for($b->refresh());
    expect($bal->allowance)->toBe(200)->and($bal->left)->toBe(165);
});

it('never reports a negative allowance after a downgrade', function () {
    $b = smsbBusiness('professional');
    smsbUsed($b, 60, smsbAt('2026-12-03 09:00'));
    $b->update(['plan_id' => Plan::where('code', 'business')->value('id')]);

    expect(SmsBalance::for($b->refresh())->left)->toBe(0);
});

it('is disabled on Starter', function () {
    $bal = SmsBalance::for(smsbBusiness('starter'));

    expect($bal->allowance)->toBe(0)->and($bal->enabled)->toBeFalse();
});

it('is disabled for a read-only business', function () {
    $bal = SmsBalance::for(smsbBusiness('business', ['trial_ends_at' => '2026-10-01']));

    expect($bal->allowance)->toBe(40)->and($bal->enabled)->toBeFalse();
});

it('is disabled when Beem is not configured', function () {
    config(['services.beem.key' => null]);

    expect(SmsBalance::for(smsbBusiness())->enabled)->toBeFalse();
});
