<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\SmsCharge;
use App\Models\SmsMessage;
use App\Models\SubscriptionEntry;
use App\Services\Sms\BeemClient;
use App\Services\Sms\BeemResult;
use App\Services\Sms\SmsBalance;
use App\Services\Sms\SmsException;
use App\Services\Sms\SmsRecipient;
use App\Services\Sms\SmsSender;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function smssBusiness(string $planCode = 'business', array $over = []): Business
{
    return paidThroughTrialEnd(Business::create($over + [
        'name' => 'Smss Biz', 'slug' => 'smss-'.uniqid(), 'industry' => 'retail', 'owner_name' => 'O',
        'is_active' => true, 'plan_id' => Plan::where('code', $planCode)->value('id'),
        'trial_ends_at' => '2027-06-30',
    ])->refresh());
}

function smssTopup(Business $b, int $qty, string $end): SubscriptionEntry
{
    return SubscriptionEntry::create([
        'business_id' => $b->id, 'type' => 'addon', 'addon_type' => 'sms', 'addon_quantity' => $qty,
        'period_start' => '2026-12-01', 'period_end' => $end, 'amount' => 1000, 'payment_method' => 'cash',
    ]);
}

/** Uses $segments of the allowance this month. */
function smssUse(Business $b, int $segments): void
{
    BusinessContext::run($b, function () use ($segments) {
        $id = DB::table('sms_messages')->insertGetId([
            'kind' => 'customer', 'phone' => '255700000000', 'message' => 'x', 'segments' => $segments,
            'status' => 'sent', 'attempts' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sms_charges')->insert(['sms_message_id' => $id, 'source' => 'allowance', 'segments' => $segments, 'created_at' => now()]);
    });
}

/** @return list<SmsRecipient> */
function smssTo(int $n): array
{
    return array_map(fn ($i) => new SmsRecipient(sprintf('0712 000 %03d', $i), label: "R{$i}"), range(1, $n));
}

function smssMessages(Business $b): array
{
    return BusinessContext::run($b, fn () => SmsMessage::with('charges')->orderBy('id')->get()->all());
}

function smssBeemOk(int $valid = 0, int $invalid = 0): void
{
    Http::fake(['beem.test/*' => Http::response(['successful' => true, 'request_id' => 'req-1', 'valid' => $valid, 'invalid' => $invalid], 200)]);
}

function smssSender(): SmsSender
{
    return app(SmsSender::class);
}

beforeEach(function () {
    config([
        'services.beem.url' => 'https://beem.test/v1/send',
        'services.beem.key' => 'k', 'services.beem.secret' => 's', 'services.beem.sender' => 'TEST',
    ]);
    Http::preventStrayRequests();
    Carbon::setTestNow(Carbon::parse('2026-12-15 10:00', 'Africa/Dar_es_Salaam'));
});

afterEach(fn () => Carbon::setTestNow());

it('charges the allowance first, then the top-up that ends first', function () {
    $b = smssBusiness();
    smssUse($b, 38);
    $janEntry = smssTopup($b, 5, '2027-01-31');
    $decEntry = smssTopup($b, 5, '2026-12-31');
    smssBeemOk(3);

    $out = smssSender()->send($b, 'customer', 'Hello', smssTo(3));

    expect($out->sent)->toBe(3)->and($out->failed)->toBe(0)->and($out->skipped)->toBe(0)
        ->and($out->segmentsCharged)->toBe(3)->and($out->messageIds)->toHaveCount(3);

    $charges = BusinessContext::run($b, fn () => SmsCharge::whereIn('sms_message_id', $out->messageIds)->orderBy('sms_message_id')->get());
    expect($charges->map(fn ($c) => [$c->source, $c->subscription_entry_id, $c->segments])->all())->toBe([
        ['allowance', null, 1],
        ['allowance', null, 1],
        ['addon', $decEntry->id, 1],
    ]);

    $bal = SmsBalance::for($b);
    expect($bal->left)->toBe(9)
        ->and(collect($bal->topups)->firstWhere('entry_id', $janEntry->id)['left'])->toBe(5);

    $rows = smssMessages($b);
    expect(collect($rows)->whereIn('id', $out->messageIds)->pluck('status')->unique()->all())->toBe(['sent'])
        ->and($rows[1]->provider_ref)->toBe('req-1')
        ->and($rows[1]->attempts)->toBe(1);
});

it('splits one long message across the allowance and two top-ups', function () {
    $b = smssBusiness();
    smssUse($b, 39);
    $late = smssTopup($b, 5, '2027-01-31');
    $early = smssTopup($b, 1, '2026-12-31');
    smssBeemOk(1);
    $text = str_repeat('a', 400); // 3 segments

    $out = smssSender()->send($b, 'customer', $text, smssTo(1));

    $charges = BusinessContext::run($b, fn () => SmsCharge::where('sms_message_id', $out->messageIds[0])->orderBy('id')->get());
    expect($out->segmentsCharged)->toBe(3)
        ->and($charges->map(fn ($c) => [$c->source, $c->subscription_entry_id, $c->segments])->all())->toBe([
            ['allowance', null, 1],
            ['addon', $early->id, 1],
            ['addon', $late->id, 1],
        ]);
});

it('charges only the recipients Beem accepts', function () {
    $b = smssBusiness();
    app()->instance(BeemClient::class, new class extends BeemClient
    {
        public function send(string $text, array $recipients): BeemResult
        {
            $ids = array_column($recipients, 'id');

            return new BeemResult(true, 'req-2', acceptedIds: array_slice($ids, 0, 2), failedIds: array_slice($ids, 2), error: 'Rejected');
        }
    });

    $out = smssSender()->send($b, 'customer', 'Hello', smssTo(3));

    expect($out->sent)->toBe(2)->and($out->failed)->toBe(1)->and($out->segmentsCharged)->toBe(2);
    $rows = smssMessages($b);
    expect(array_map(fn ($m) => [$m->status, $m->charges->count()], $rows))->toBe([
        ['sent', 1], ['sent', 1], ['failed', 0],
    ])->and(SmsBalance::for($b)->left)->toBe(38);
});

it('keeps every recipient sent and notes Beem\'s warning when Beem counts some invalid', function () {
    $b = smssBusiness();
    smssBeemOk(2, 1);

    $out = smssSender()->send($b, 'customer', 'Hello', smssTo(3));

    expect($out->sent)->toBe(3)->and($out->segmentsCharged)->toBe(3);
    expect(array_map(fn ($m) => [$m->status, $m->error], smssMessages($b)))
        ->toBe(array_fill(0, 3, ['sent', 'Beem rejected 1 recipient(s)']));
});

it('charges nothing when Beem fails', function () {
    $b = smssBusiness();
    Http::fake(['beem.test/*' => Http::response('boom', 500)]);

    $out = smssSender()->send($b, 'customer', 'Hello', smssTo(3));

    expect($out->sent)->toBe(0)->and($out->failed)->toBe(3)->and($out->segmentsCharged)->toBe(0);
    $rows = smssMessages($b);
    expect(array_map(fn ($m) => [$m->status, $m->charges->count(), $m->error], $rows))
        ->toBe(array_fill(0, 3, ['failed', 0, 'Beem returned HTTP 500']))
        ->and(SmsBalance::for($b)->left)->toBe(40);
});

it('refuses a send larger than what is left and writes nothing', function () {
    $b = smssBusiness();
    smssUse($b, 28);
    Http::fake();

    expect(fn () => smssSender()->send($b, 'customer', 'Hello', smssTo(25)))
        ->toThrow(SmsException::class, 'You need 25 SMS but have 12 left.');

    expect(smssMessages($b))->toHaveCount(1);
    Http::assertNothingSent();
});

it('normalises phones and skips invalid ones without charging them', function () {
    $b = smssBusiness();
    smssBeemOk(3);
    $to = [
        new SmsRecipient('0758 997 097', label: 'local'),
        new SmsRecipient('+255758997097', label: 'international'),
        new SmsRecipient('758997097', label: 'bare'),
        new SmsRecipient('', label: 'blank'),
        new SmsRecipient('abc', label: 'letters'),
        new SmsRecipient(null, label: 'none'),
    ];

    $out = smssSender()->send($b, 'customer', 'Hello', $to);

    expect($out->sent)->toBe(3)->and($out->skipped)->toBe(3)->and($out->segmentsCharged)->toBe(3)
        ->and($out->messageIds)->toHaveCount(6);
    expect(array_map(fn ($m) => [$m->status, $m->phone, $m->charges->count()], smssMessages($b)))->toBe([
        ['sent', '255758997097', 1],
        ['sent', '255758997097', 1],
        ['sent', '255758997097', 1],
        ['skipped', null, 0],
        ['skipped', null, 0],
        ['skipped', null, 0],
    ]);
    Http::assertSent(fn (Request $r) => array_column($r->data()['recipients'], 'dest_addr') === array_fill(0, 3, '255758997097'));
    Http::assertSentCount(1);
});

it('never calls Beem when no recipient has a valid phone', function () {
    $b = smssBusiness();
    Http::fake();

    $out = smssSender()->send($b, 'customer', 'Hello', [new SmsRecipient('abc')]);

    expect($out->skipped)->toBe(1)->and($out->sent)->toBe(0)->and($out->segmentsCharged)->toBe(0);
    Http::assertNothingSent();
});

it('never lets left go below zero across two sends', function () {
    $b = smssBusiness();
    smssUse($b, 37);
    smssBeemOk(2);

    smssSender()->send($b, 'customer', 'Hello', smssTo(2));
    expect(SmsBalance::for($b)->left)->toBe(1);

    expect(fn () => smssSender()->send($b, 'customer', 'Hello', smssTo(2)))
        ->toThrow(SmsException::class, 'You need 2 SMS but have 1 left.');
    expect(SmsBalance::for($b)->left)->toBe(1);
    Http::assertSentCount(1);
});

it('refuses when SMS is not enabled', function () {
    Http::fake();

    expect(fn () => smssSender()->send(smssBusiness('starter'), 'customer', 'Hello', smssTo(1)))
        ->toThrow(SmsException::class);
    Http::assertNothingSent();
});

it('records who sent it, the kind and the period key', function () {
    $b = smssBusiness();
    smssBeemOk(1);

    smssSender()->send($b, 'summary', 'Summary', smssTo(1), null, 'daily:2026-12-14');

    $m = smssMessages($b)[0];
    expect([$m->kind, $m->period_key, $m->message, $m->segments])->toBe(['summary', 'daily:2026-12-14', 'Summary', 1]);
});

// Review Focus 1. Business 1 is used because the other connection only sees committed rows.
it('waits for the business row lock held by another transaction', function () {
    $b = Business::findOrFail(1);
    $before = BusinessContext::run($b, fn () => DB::table('sms_messages')->count());
    Http::fake();

    $other = DB::connection('pgsql_owner');
    $other->beginTransaction();
    try {
        $other->selectOne('SELECT id FROM businesses WHERE id = 1 FOR UPDATE');

        DB::statement("SET LOCAL lock_timeout = '300ms'");
        expect(fn () => smssSender()->send($b, 'customer', 'Hello', smssTo(1)))
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $other->rollBack();
    }

    expect(BusinessContext::run($b, fn () => DB::table('sms_messages')->count()))->toBe($before);
    Http::assertNothingSent();
});
