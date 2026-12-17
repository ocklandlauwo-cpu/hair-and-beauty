<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\SmsMessage;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Services\Sms\SmsBalance;
use App\Services\Sms\SmsSender;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * SMS Task 5: sms:send-summaries — claims, retries, skipped re-checks, stale pending recovery.
 */

function sscBusiness(string $plan = 'business'): Business
{
    $b = Business::create([
        'name' => 'Summary Biz', 'slug' => 'ssc-'.uniqid(), 'industry' => 'retail', 'owner_name' => 'O',
        'is_active' => true, 'plan_id' => Plan::where('code', $plan)->value('id'),
        'trial_ends_at' => '2027-06-30',
    ])->refresh();
    paidThroughTrialEnd($b);
    BusinessContext::run($b, fn () => DB::table('locations')->insert([
        'name' => 'Kariakoo', 'type' => 'shop', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));

    return $b->refresh();
}

function sscAdmin(Business $b, ?string $phone, array $over = []): User
{
    return User::factory()->admin()->create($over + ['business_id' => $b->id, 'phone' => $phone]);
}

/** @param  list<User>  $recipients */
function sscEnable(Business $b, array $recipients, string $frequency = 'daily'): void
{
    $b->update(['settings' => ($b->settings ?? []) + [
        'sms_summary_frequency' => $frequency,
        'sms_summary_recipients' => array_map(fn (User $u) => $u->id, $recipients),
    ]]);
}

function sscAt(string $local): void
{
    Carbon::setTestNow(Carbon::parse($local, 'Africa/Dar_es_Salaam'));
}

function sscRun(): void
{
    test()->artisan('sms:send-summaries')->assertSuccessful();
}

/** @return list<SmsMessage> */
function sscRows(Business $b): array
{
    return BusinessContext::run($b, fn () => SmsMessage::with('charges')->orderBy('id')->get()->all());
}

function sscUseAll(Business $b, int $segments): void
{
    BusinessContext::run($b, function () use ($segments) {
        $id = DB::table('sms_messages')->insertGetId([
            'kind' => 'customer', 'phone' => '255700000000', 'message' => 'x', 'segments' => $segments,
            'status' => 'sent', 'attempts' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sms_charges')->insert(['sms_message_id' => $id, 'source' => 'allowance', 'segments' => $segments, 'created_at' => now()]);
    });
}

function sscBeem(int $status = 200): void
{
    Http::fake(['beem.test/*' => $status === 200
        ? Http::response(['successful' => true, 'request_id' => 'req-s', 'valid' => 1, 'invalid' => 0], 200)
        : Http::response(['message' => 'boom'], $status)]);
}

beforeEach(function () {
    config([
        'services.beem.url' => 'https://beem.test/v1/send',
        'services.beem.key' => 'k', 'services.beem.secret' => 's', 'services.beem.sender' => 'TEST',
    ]);
    Http::preventStrayRequests();
});

afterEach(fn () => Carbon::setTestNow());

it('sends the summary once to each recipient, and not again in the same minute', function () {
    sscAt('2026-12-09 07:00');
    $b = sscBusiness();
    $a1 = sscAdmin($b, '0712 111 001');
    $a2 = sscAdmin($b, '+255712111002');
    sscEnable($b, [$a1, $a2]);
    sscBeem();

    sscRun();
    sscRun();

    Http::assertSentCount(1);
    Http::assertSent(fn ($req) => collect($req['recipients'])->pluck('dest_addr')->sort()->values()->all() === ['255712111001', '255712111002']
        && $req['message'] === 'Summary Biz: Tue 8 Dec Sales TZS 0 (0 sales), profit TZS 0.');

    $rows = sscRows($b);
    expect($rows)->toHaveCount(2)
        ->and(collect($rows)->map(fn ($m) => [$m->kind, $m->status, $m->period_key, $m->attempts, $m->charges->sum('segments')])->unique()->values()->all())
        ->toBe([['summary', 'sent', 'daily:2026-12-08', 1, 1]])
        ->and(collect($rows)->pluck('user_id')->sort()->values()->all())->toBe([$a1->id, $a2->id]);
});

it('ignores recipients without a phone, inactive ones and ones no longer Administrators', function () {
    sscAt('2026-12-09 07:00');
    $b = sscBusiness();
    $ok = sscAdmin($b, '0712 111 011');
    $noPhone = sscAdmin($b, null);
    $inactive = sscAdmin($b, '0712 111 012', ['is_active' => false]);
    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'phone' => '0712 111 013']);
    sscEnable($b, [$ok, $noPhone, $inactive, $seller]);
    sscBeem();

    sscRun();

    expect(collect(sscRows($b))->map(fn ($m) => [$m->user_id, $m->status])->all())->toBe([[$ok->id, 'sent']]);
});

it('retries a failed summary every 10 minutes and stops after 3 attempts', function () {
    sscAt('2026-12-09 07:00');
    $b = sscBusiness();
    sscEnable($b, [sscAdmin($b, '0712 111 021')]);
    sscBeem(500);

    sscRun();                       // attempt 1
    sscAt('2026-12-09 07:05');
    sscRun();                       // too soon
    sscAt('2026-12-09 07:10');
    sscRun();                       // attempt 2
    sscAt('2026-12-09 07:20');
    sscRun();                       // attempt 3
    sscAt('2026-12-09 07:30');
    sscRun();                       // gives up
    sscAt('2026-12-09 09:00');
    sscRun();

    Http::assertSentCount(3);
    $rows = sscRows($b);
    expect(collect($rows)->map(fn ($m) => [$m->status, $m->attempts, $m->charges->count()])->all())
        ->toBe([['failed', 1, 0], ['failed', 2, 0], ['failed', 3, 0]])
        ->and(SmsBalance::for($b)->left)->toBe(40);
});

it('sends on the retry when Beem recovers', function () {
    sscAt('2026-12-09 07:00');
    $b = sscBusiness();
    sscEnable($b, [sscAdmin($b, '0712 111 031')]);
    Http::fake(['beem.test/*' => Http::sequence()
        ->push(['message' => 'boom'], 500)
        ->push(['successful' => true, 'request_id' => 'req-s', 'valid' => 1, 'invalid' => 0], 200)]);
    sscRun();

    sscAt('2026-12-09 07:10');
    sscRun();
    sscRun();

    Http::assertSentCount(2);
    expect(collect(sscRows($b))->map(fn ($m) => [$m->status, $m->attempts, $m->charges->count()])->all())
        ->toBe([['failed', 1, 0], ['sent', 2, 1]]);
});

it('leaves a period to the process whose claim won (unique index) and does not call Beem', function () {
    sscAt('2026-12-09 07:30');
    $b = sscBusiness();
    $admin = sscAdmin($b, '0712 111 035');
    sscEnable($b, [$admin]);
    // Another process already holds the sent row; a later failed row makes this run try again.
    BusinessContext::run($b, function () use ($admin) {
        foreach (['sent', 'failed'] as $status) {
            DB::table('sms_messages')->insert([
                'kind' => 'summary', 'phone' => '255712111035', 'user_id' => $admin->id, 'message' => 'x', 'segments' => 1,
                'status' => $status, 'attempts' => 1, 'period_key' => 'daily:2026-12-08',
                'created_at' => now()->subMinutes(20), 'updated_at' => now()->subMinutes(20),
            ]);
        }
    });
    sscBeem();

    sscRun();

    Http::assertNothingSent();
    expect(collect(sscRows($b))->pluck('status')->all())->toBe(['sent', 'failed'])
        ->and(SmsBalance::for($b)->left)->toBe(40);
});

it('skips a summary when no SMS is left and sends it at the next hourly re-check after a top-up', function () {
    sscAt('2026-12-09 07:00');
    $b = sscBusiness();
    sscEnable($b, [sscAdmin($b, '0712 111 041')]);
    sscUseAll($b, 40);
    sscBeem();

    sscRun();
    $rows = sscRows($b);
    expect($rows)->toHaveCount(2)
        ->and([$rows[1]->kind, $rows[1]->status, $rows[1]->error, $rows[1]->period_key, $rows[1]->charges->count()])
        ->toBe(['summary', 'skipped', 'Summary not sent: no SMS left this month.', 'daily:2026-12-08', 0]);

    // A top-up arrives at 07:30, but the re-check is hourly.
    SubscriptionEntry::create([
        'business_id' => $b->id, 'type' => 'addon', 'addon_type' => 'sms', 'addon_quantity' => 10,
        'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'amount' => 1000, 'payment_method' => 'cash',
    ]);
    sscAt('2026-12-09 07:30');
    sscRun();
    Http::assertNothingSent();

    sscAt('2026-12-09 08:00');
    sscRun();

    Http::assertSentCount(1);
    $rows = sscRows($b);
    expect(collect($rows)->skip(1)->map(fn ($m) => [$m->status, $m->attempts])->values()->all())
        ->toBe([['skipped', 0], ['sent', 1]])
        ->and(SmsBalance::for($b)->left)->toBe(9);
});

it('keeps re-checking a skipped summary hourly without adding rows while still short', function () {
    sscAt('2026-12-09 07:00');
    $b = sscBusiness();
    sscEnable($b, [sscAdmin($b, '0712 111 051')]);
    sscUseAll($b, 40);
    sscBeem();

    sscRun();
    sscAt('2026-12-09 08:00');
    sscRun();
    sscAt('2026-12-09 09:00');
    sscRun();

    Http::assertNothingSent();
    $summaries = collect(sscRows($b))->where('kind', 'summary')->values();
    expect($summaries)->toHaveCount(1)
        ->and($summaries[0]->status)->toBe('skipped')
        ->and($summaries[0]->updated_at->equalTo(Carbon::parse('2026-12-09 09:00', 'Africa/Dar_es_Salaam')))->toBeTrue();
});

it('does not re-check a skipped summary after 23:00', function () {
    sscAt('2026-12-09 07:00');
    $b = sscBusiness();
    sscEnable($b, [sscAdmin($b, '0712 111 061')]);
    sscUseAll($b, 40);
    sscBeem();
    sscRun();

    SubscriptionEntry::create([
        'business_id' => $b->id, 'type' => 'addon', 'addon_type' => 'sms', 'addon_quantity' => 10,
        'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'amount' => 1000, 'payment_method' => 'cash',
    ]);
    sscAt('2026-12-09 23:01');
    sscRun();

    Http::assertNothingSent();
    expect(collect(sscRows($b))->where('kind', 'summary')->pluck('status')->all())->toBe(['skipped']);
});

it('sends nothing before 07:00, even when a summary is due', function () {
    sscAt('2026-12-09 01:00');
    $b = sscBusiness();
    sscEnable($b, [sscAdmin($b, '0712 111 111')]);
    sscBeem();

    sscRun();

    Http::assertNothingSent();
    expect(sscRows($b))->toBe([]);

    sscAt('2026-12-09 07:00');
    sscRun();

    Http::assertSent(fn ($req) => str_contains($req['message'], 'Tue 8 Dec'));
    expect(collect(sscRows($b))->pluck('period_key')->all())->toBe(['daily:2026-12-08']);
});

it('does not retry a failed summary from 23:00, and moves on to the new period at 07:00', function () {
    sscAt('2026-12-09 22:55');
    $b = sscBusiness();
    sscEnable($b, [sscAdmin($b, '0712 111 121')]);
    Http::fake(['beem.test/*' => Http::sequence()
        ->push(['message' => 'boom'], 500)
        ->push(['successful' => true, 'request_id' => 'req-s', 'valid' => 1, 'invalid' => 0], 200)]);

    sscRun();                       // attempt 1 fails at 22:55
    sscAt('2026-12-09 23:05');
    sscRun();                       // outside 07:00-23:00: no retry
    Http::assertSentCount(1);

    sscAt('2026-12-10 07:00');
    sscRun();                       // the latest period is now 9 Dec: send that, not the old retry

    Http::assertSentCount(2);
    expect(collect(sscRows($b))->map(fn ($m) => [$m->period_key, $m->status, $m->attempts])->all())
        ->toBe([['daily:2026-12-08', 'failed', 1], ['daily:2026-12-09', 'sent', 1]]);
});

it('retries a failed summary at 07:00 the next morning while it is still the latest period', function () {
    sscAt('2026-12-07 22:55');      // Monday: the weekly summary for 30 Nov-6 Dec
    $b = sscBusiness();
    sscEnable($b, [sscAdmin($b, '0712 111 131')], 'weekly');
    Http::fake(['beem.test/*' => Http::sequence()
        ->push(['message' => 'boom'], 500)
        ->push(['successful' => true, 'request_id' => 'req-s', 'valid' => 1, 'invalid' => 0], 200)]);

    sscRun();
    sscAt('2026-12-07 23:05');
    sscRun();
    sscAt('2026-12-08 06:59');
    sscRun();
    Http::assertSentCount(1);

    sscAt('2026-12-08 07:00');
    sscRun();

    Http::assertSentCount(2);
    expect(collect(sscRows($b))->map(fn ($m) => [$m->period_key, $m->status, $m->attempts])->all())
        ->toBe([['weekly:2026-11-30', 'failed', 1], ['weekly:2026-11-30', 'sent', 2]]);
});

it('still expires interrupted sends outside the sending hours', function () {
    sscAt('2026-12-09 02:00');
    $b = sscBusiness();
    $id = BusinessContext::run($b, fn () => DB::table('sms_messages')->insertGetId([
        'kind' => 'customer', 'phone' => '255712111141', 'message' => 'x', 'segments' => 1,
        'status' => 'pending', 'attempts' => 0, 'created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10),
    ]));

    sscRun();

    expect(collect(sscRows($b))->firstWhere('id', $id)->status)->toBe('failed');
});

it('does nothing for a Starter business', function () {
    sscAt('2026-12-09 07:00');
    $b = sscBusiness('starter');
    sscEnable($b, [sscAdmin($b, '0712 111 071')]);
    sscBeem();

    sscRun();

    Http::assertNothingSent();
    expect(sscRows($b))->toBe([]);
});

it('does nothing when summaries are off', function () {
    sscAt('2026-12-09 07:00');
    $b = sscBusiness();
    sscEnable($b, [sscAdmin($b, '0712 111 081')], 'off');
    sscBeem();

    sscRun();

    Http::assertNothingSent();
    expect(sscRows($b))->toBe([]);
});

it('expires a pending row older than 5 minutes and gives its SMS back', function () {
    sscAt('2026-12-09 10:00');
    $b = sscBusiness();
    [$old, $fresh] = BusinessContext::run($b, function () {
        $make = function (string $at) {
            $id = DB::table('sms_messages')->insertGetId([
                'kind' => 'customer', 'phone' => '255712111091', 'message' => 'x', 'segments' => 1,
                'status' => 'pending', 'attempts' => 0, 'created_at' => $at, 'updated_at' => $at,
            ]);
            DB::table('sms_charges')->insert(['sms_message_id' => $id, 'source' => 'allowance', 'segments' => 1, 'created_at' => $at]);

            return $id;
        };

        return [$make(now()->subMinutes(6)->toDateTimeString()), $make(now()->subMinutes(2)->toDateTimeString())];
    });
    expect(SmsBalance::for($b)->left)->toBe(38);

    $expired = app(SmsSender::class)->expireStale($b, Carbon::now());

    $rows = collect(sscRows($b))->keyBy('id');
    expect($expired)->toBe(1)
        ->and([$rows[$old]->status, $rows[$old]->error, $rows[$old]->attempts, $rows[$old]->charges->count()])->toBe(['failed', 'Send interrupted', 1, 0])
        ->and([$rows[$fresh]->status, $rows[$fresh]->error, $rows[$fresh]->attempts, $rows[$fresh]->charges->count()])->toBe(['pending', null, 0, 1])
        ->and(SmsBalance::for($b)->left)->toBe(39);
});

it('recovers an interrupted summary on the next run and retries it 10 minutes later', function () {
    sscAt('2026-12-09 07:00');
    $b = sscBusiness();
    $admin = sscAdmin($b, '0712 111 101');
    sscEnable($b, [$admin]);
    // A run that crashed after claiming: pending row with its charge.
    BusinessContext::run($b, function () use ($admin) {
        $id = DB::table('sms_messages')->insertGetId([
            'kind' => 'summary', 'phone' => '255712111101', 'user_id' => $admin->id, 'message' => 'x', 'segments' => 1,
            'status' => 'pending', 'attempts' => 0, 'period_key' => 'daily:2026-12-08', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sms_charges')->insert(['sms_message_id' => $id, 'source' => 'allowance', 'segments' => 1, 'created_at' => now()]);
    });
    sscBeem();

    sscAt('2026-12-09 07:03');
    sscRun();                       // still pending: nothing
    sscAt('2026-12-09 07:06');
    sscRun();                       // expired → failed (attempt 1), too soon to retry
    Http::assertNothingSent();
    sscAt('2026-12-09 07:16');
    sscRun();                       // retried

    Http::assertSentCount(1);
    expect(collect(sscRows($b))->map(fn ($m) => [$m->status, $m->attempts, $m->error])->all())
        ->toBe([['failed', 1, 'Send interrupted'], ['sent', 2, null]])
        ->and(SmsBalance::for($b)->left)->toBe(39);
});

it('schedules sms:send-summaries every minute and no longer the email reports', function () {
    $commands = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command)->all();

    $summary = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'sms:send-summaries'));
    expect($summary)->not->toBeNull()
        ->and($summary->expression)->toBe('* * * * *')
        ->and($summary->withoutOverlapping)->toBeTrue()
        ->and($summary->expiresAt)->toBe(5)
        ->and(implode("\n", $commands))->not->toContain('reports:send-weekly')
        ->and(implode("\n", $commands))->not->toContain('reports:send-monthly');
});
