<?php

use App\Models\Business;
use App\Models\SmsMessage;
use App\Support\BusinessContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function smsOtherBusiness(): Business
{
    return Business::create(['name' => 'Sms Other', 'slug' => 'sms-other-'.uniqid(), 'owner_name' => 'Owner', 'industry' => 'retail']);
}

function smsRow(array $over = []): array
{
    return array_merge([
        'kind' => 'summary', 'phone' => '255758997097', 'message' => 'Hello', 'segments' => 1,
        'status' => 'pending', 'attempts' => 0, 'period_key' => 'daily:2026-12-08',
        'created_at' => now(), 'updated_at' => now(),
    ], $over);
}

it('keeps sms tables tenant-isolated', function () {
    $b = smsOtherBusiness();

    $id = BusinessContext::run($b, function () use ($b) {
        $id = DB::table('sms_messages')->insertGetId(smsRow());
        DB::table('sms_charges')->insert(['sms_message_id' => $id, 'source' => 'allowance', 'segments' => 1, 'created_at' => now()]);
        expect((int) DB::table('sms_messages')->where('id', $id)->value('business_id'))->toBe($b->id);

        return $id;
    });

    BusinessContext::run($b, function () use ($id) {
        expect(SmsMessage::find($id)->charges)->toHaveCount(1);
    });

    BusinessContext::run(1, function () use ($id) {
        expect(DB::table('sms_messages')->where('id', $id)->exists())->toBeFalse()
            ->and(DB::table('sms_charges')->where('sms_message_id', $id)->exists())->toBeFalse();
    });

    BusinessContext::run($b, fn () => DB::table('sms_messages')->where('id', $id)->delete());
});

it('rejects a second pending or sent summary for the same period and phone', function () {
    $b = smsOtherBusiness();

    foreach (['pending', 'sent'] as $status) {
        BusinessContext::run($b, function () use ($status) {
            DB::beginTransaction();
            try {
                DB::table('sms_messages')->insert(smsRow(['status' => $status, 'period_key' => "daily:{$status}"]));
                expect(fn () => DB::table('sms_messages')->insert(smsRow(['status' => 'pending', 'period_key' => "daily:{$status}"])))
                    ->toThrow(QueryException::class);
            } finally {
                DB::rollBack();
            }
        });
    }
});

it('allows a new summary row after a failed one', function () {
    $b = smsOtherBusiness();

    BusinessContext::run($b, function () {
        DB::table('sms_messages')->insert(smsRow(['status' => 'failed']));
        DB::table('sms_messages')->insert(smsRow(['status' => 'pending']));
        expect(DB::table('sms_messages')->count())->toBe(2);
        DB::table('sms_messages')->delete();
    });
});

it('rejects unknown kind and status', function () {
    $b = smsOtherBusiness();

    foreach ([['kind' => 'bogus'], ['status' => 'bogus']] as $bad) {
        BusinessContext::run($b, function () use ($bad) {
            DB::beginTransaction();
            try {
                expect(fn () => DB::table('sms_messages')->insert(smsRow($bad)))->toThrow(QueryException::class);
            } finally {
                DB::rollBack();
            }
        });
    }
});
