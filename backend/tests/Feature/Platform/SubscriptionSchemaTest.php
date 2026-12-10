<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\SubscriptionEntry;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function subscriptionEntryRow(array $overrides = []): array
{
    return array_merge([
        'business_id' => 1,
        'type' => 'extension',
        'period_start' => '2030-01-01',
        'period_end' => '2030-01-10',
        'amount' => 0,
        'note' => 'Test extension',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

test('the three plans are seeded with the price sheet values', function () {
    $plans = Plan::where('business_type', 'retail')->orderBy('id')->get()->keyBy('code');

    expect($plans->keys()->all())->toBe(['starter', 'business', 'professional']);

    $expected = [
        'starter' => ['Starter', '25000.00', '287500.00', 1, 3, 2000, 0, []],
        'business' => ['Business', '40000.00', '460000.00', 3, 10, 10000, 40,
            ['bank_cash', 'purchase_forecast', 'branch_transfers', 'attendance']],
        'professional' => ['Professional', '75000.00', '862500.00', 6, 30, 10000, 200,
            ['bank_cash', 'purchase_forecast', 'branch_transfers', 'attendance',
                'consolidated_dashboard', 'branch_comparison', 'excel_pdf_reports', 'priority_support',
                'ai_reports', 'asked_products']],
    ];

    foreach ($expected as $code => [$name, $monthly, $annual, $shops, $users, $products, $sms, $features]) {
        $p = $plans[$code];
        expect($p->name)->toBe($name)
            ->and($p->monthly_price)->toBe($monthly)
            ->and($p->annual_price)->toBe($annual)
            ->and($p->max_shops)->toBe($shops)
            ->and($p->max_users)->toBe($users)
            ->and($p->max_products)->toBe($products)
            ->and($p->sms_per_month)->toBe($sms)
            ->and($p->features)->toBe($features)
            ->and($p->is_active)->toBeTrue();
    }
});

test('Hair & Beauty is on Professional with one migrated annual entry', function () {
    $b = Business::findOrFail(1);

    expect($b->owner_name)->toBe('SmartOne Company')
        ->and($b->plan->code)->toBe('professional')
        ->and($b->trial_ends_at)->toBeNull();

    $entries = $b->subscriptionEntries()->notVoided()->get();
    expect($entries)->toHaveCount(1);

    $e = $entries->first();
    expect($e->type)->toBe('subscription')
        ->and($e->billing_cycle)->toBe('annual')
        ->and($e->plan_id)->toBe($b->plan_id)
        ->and($e->period_start->toDateString())->toBe('2026-11-26')
        ->and($e->period_end->toDateString())->toBe('2027-11-25')
        ->and($e->amount)->toBe('862500.00')
        ->and($e->payment_method)->toBe('other')
        ->and($e->paid_at?->toDateString())->toBe('2026-11-26')
        ->and($e->note)->toBe('Migrated: paid 12 months at platform launch');
});

test('no business is left without an owner name', function () {
    expect(DB::table('businesses')->whereNull('owner_name')->count())->toBe(0);
});

/**
 * Replays the Hair & Beauty migration against pre-migration-shaped data: on the owner
 * connection, in a transaction that is always rolled back, owner_name is made nullable
 * again and another business without an owner is inserted.
 */
test('the migration backfills other businesses without an owner instead of aborting', function () {
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();

    try {
        // The owner connection is outside the test transaction; fail fast rather than wait on a lock.
        $owner->statement("SET LOCAL lock_timeout = '5s'");
        $owner->statement('ALTER TABLE businesses ALTER COLUMN owner_name DROP NOT NULL');
        $id = $owner->table('businesses')->insertGetId([
            'name' => 'Prod Test Biz', 'slug' => 'prod-test-'.uniqid(), 'industry' => 'retail',
            'owner_name' => null, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_11_27_090400_migrate_hair_beauty_subscription.php');
        $migration->up();

        expect($owner->table('businesses')->where('id', $id)->value('owner_name'))->toBe('Owner not set')
            ->and($owner->table('businesses')->where('id', 1)->value('owner_name'))->toBe('SmartOne Company')
            ->and($owner->table('subscription_entries')->where('business_id', 1)->whereNull('voided_at')->count())->toBe(1)
            ->and($owner->selectOne("SELECT is_nullable FROM information_schema.columns WHERE table_name = 'businesses' AND column_name = 'owner_name'")->is_nullable)->toBe('NO');
    } finally {
        $owner->rollBack();
    }
});

/**
 * Replays the 090600 trial migration on the owner connection, in a transaction that is
 * always rolled back: a hand-made business with no entries and no trial gets a trial
 * ending today + 29 (Dar es Salaam); a business with a subscription entry is untouched.
 */
test('the trial migration gives hand-made businesses a 30-day trial and leaves paying ones alone', function () {
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();

    try {
        $owner->statement("SET LOCAL lock_timeout = '5s'");
        $row = fn (string $name) => [
            'name' => $name, 'slug' => 'trial-replay-'.uniqid(), 'industry' => 'retail',
            'owner_name' => 'Someone', 'is_active' => true, 'trial_ends_at' => null,
            'created_at' => now(), 'updated_at' => now(),
        ];
        $bare = $owner->table('businesses')->insertGetId($row('Bare Biz'));
        $paying = $owner->table('businesses')->insertGetId($row('Paying Biz'));
        $owner->table('subscription_entries')->insert(subscriptionEntryRow([
            'business_id' => $paying, 'type' => 'subscription', 'billing_cycle' => 'monthly',
            'plan_id' => $owner->table('plans')->where('code', 'starter')->value('id'),
            'period_start' => '2020-01-01', 'period_end' => '2020-01-31', 'amount' => 25000,
            'payment_method' => 'cash', 'paid_at' => '2020-01-01', 'note' => null,
        ]));

        $migration = require database_path('migrations/2026_11_27_090600_give_existing_businesses_trial.php');
        $migration->up();

        $expected = \App\Support\Subscription\SubscriptionPeriod::today()->addDays(29)->toDateString();
        $bareBiz = Business::on('pgsql_owner')->findOrFail($bare);

        expect(substr((string) $owner->table('businesses')->where('id', $bare)->value('trial_ends_at'), 0, 10))->toBe($expected)
            ->and(\App\Support\Subscription\AccessStatus::for($bareBiz)->status)->toBe('trial')
            ->and($owner->table('businesses')->where('id', $paying)->value('trial_ends_at'))->toBeNull()
            ->and($owner->table('businesses')->where('id', 1)->value('trial_ends_at'))->toBeNull();
    } finally {
        $owner->rollBack();
    }
});

test('an extension needs a note', function () {
    expect(fn () => DB::transaction(fn () => DB::table('subscription_entries')->insert(subscriptionEntryRow(['note' => null]))))
        ->toThrow(QueryException::class, 'subscription_entries_extension_note_check');
});

test('an unknown payment method is rejected', function () {
    expect(fn () => DB::transaction(fn () => DB::table('subscription_entries')->insert(subscriptionEntryRow(['payment_method' => 'visa']))))
        ->toThrow(QueryException::class, 'subscription_entries_payment_method_check');
});

test('a subscription needs a plan and a billing cycle', function () {
    expect(fn () => DB::transaction(fn () => DB::table('subscription_entries')->insert(subscriptionEntryRow(['type' => 'subscription']))))
        ->toThrow(QueryException::class, 'subscription_entries_subscription_plan_check');
});

test('a period cannot end before it starts', function () {
    expect(fn () => DB::transaction(fn () => DB::table('subscription_entries')->insert(subscriptionEntryRow(['period_end' => '2029-12-31']))))
        ->toThrow(QueryException::class, 'subscription_entries_period_check');
});

test('a valid extension is accepted and voided entries are excluded by notVoided', function () {
    $id = DB::table('subscription_entries')->insertGetId(subscriptionEntryRow(['voided_at' => now(), 'void_reason' => 'Mistake']));

    expect(SubscriptionEntry::find($id)->voided_at)->not->toBeNull()
        ->and(SubscriptionEntry::notVoided()->whereKey($id)->exists())->toBeFalse();
});

test('a super admin cannot have a location', function () {
    $locId = DB::table('locations')->insertGetId([
        'name' => 'SaLoc'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $sa = User::factory()->superAdmin()->create();

    expect(fn () => DB::transaction(fn () => DB::table('users')->where('id', $sa->id)->update(['location_id' => $locId])))
        ->toThrow(QueryException::class, 'users_super_admin_no_location_check');
});

test('the impersonation log accepts a row', function () {
    $sa = User::factory()->superAdmin()->create();
    $admin = User::factory()->admin()->create();

    $id = DB::table('impersonation_logs')->insertGetId([
        'super_admin_id' => $sa->id, 'business_id' => 1, 'user_id' => $admin->id,
        'token_id' => null, 'started_at' => now(), 'ip' => '127.0.0.1', 'user_agent' => 'pest',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(\App\Models\ImpersonationLog::find($id)->started_at)->not->toBeNull();
});
